<?php

namespace App\Domain\Communications\Jobs;

use App\Domain\Communications\Audience\Addresses;
use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeEmails;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeMessages;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Communications\Support\EmailChannel;
use App\Domain\Communications\Support\SendingRules;
use App\Domain\Communications\Templates\TemplateRenderer;
use App\Domain\Repurchase\Actions\StockGate;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Delivers one message: WhatsApp through Bridge when the company has it connected
 * (an approved template, see BridgeMessages), email through Bridge when the company
 * also has a default sender (see BridgeEmails), otherwise through the tenant's HTTP relay. Every rule is checked
 * again right before sending, because consent or purchases may have changed
 * since the message was scheduled. The tenant context comes from the job payload.
 */
class DeliverCommunicationMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public readonly int $messageId) {}

    public function handle(TenantContext $context, SendingRules $rules, TemplateRenderer $renderer, StockGate $stock): void
    {
        if (! Feature::active('b2c')) {
            return;
        }
        $message = CommunicationMessage::query()->with(['journey', 'template', 'account', 'contact', 'product'])->find($this->messageId);
        if ($message === null || in_array($message->status, CommunicationMessage::FINAL, true)) {
            return;
        }
        $tenant = $context->getOrFail();
        $settings = CommunicationSettings::of($tenant);
        $sender = $message->channel === 'email' ? EmailChannel::forJourneys($tenant) : null;
        $bridge = $message->channel === 'whatsapp' || $sender !== null ? BridgeSettings::of($tenant) : null;
        $bridge = $bridge?->configured() ? $bridge : null;

        // One delivery at a time per contact and channel, so two messages can't both slip under the frequency cap.
        Cache::lock("communications:{$message->tenant_id}:{$message->contact_id}:{$message->channel}", 60)
            ->block(30, fn () => $this->deliver($message->refresh(), $settings, $rules, $renderer, $stock, $bridge, $sender));
    }

    private function deliver(CommunicationMessage $message, CommunicationSettings $settings, SendingRules $rules, TemplateRenderer $renderer, StockGate $stock, ?BridgeSettings $bridge, ?EmailChannel $sender): void
    {
        if (in_array($message->status, CommunicationMessage::FINAL, true)) {
            return;
        }
        $outcome = $this->check($message, $settings, $rules, $bridge);
        if ($outcome !== null) {
            $message->update($outcome);

            return;
        }
        // Stock is asked again right before sending: it may have run out since the message was scheduled.
        if ($message->product_id !== null && ! $stock->apply($message, $stock->decide($message->account_id, $message->product_id))) {
            return;
        }

        $contact = $message->contact;
        $recipient = $message->channel === 'email' ? $contact?->email : $contact?->phone;
        if (blank($recipient)) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'missing_destination']);

            return;
        }
        $template = $message->template;
        // The variables mapped to a Bridge template count too (a form link is made only when used).
        $mapped = array_map(fn ($key) => '{{ '.$key.' }}', array_values((array) ($template?->bridge['variables'] ?? [])));
        $values = $renderer->valuesFor($message, [(string) $template?->subject, (string) $template?->body, ...$mapped]);
        $subject = $renderer->render($template?->subject, $values);
        $body = $renderer->render($template?->body, $values);

        if ($bridge !== null && $sender !== null) {
            $this->sendEmail($message, $bridge, $sender, (string) $recipient, $subject, $body);

            return;
        }
        if ($bridge !== null && $template !== null) {
            $this->sendThroughBridge($message, $bridge, $template, (string) $recipient, $renderer, $values, $body);

            return;
        }

        try {
            $response = Http::withToken((string) ($settings->gateway['token'] ?? ''))
                ->withHeaders(['Idempotency-Key' => $message->dedupe_key])
                ->timeout(15)
                ->post((string) ($settings->gateway['endpoint'] ?? ''), [
                    'channel' => $message->channel,
                    'to' => $recipient,
                    'from' => $settings->gateway['from'] ?? null,
                    'subject' => $subject,
                    'body' => $body,
                    'idempotency_key' => $message->dedupe_key,
                    'metadata' => ['message_id' => $message->id, 'tenant_id' => $message->tenant_id],
                ])
                ->throw();
        } catch (Throwable $error) {
            $message->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 2000)]);

            throw $error;
        }

        $message->update([
            'status' => 'sent',
            'sent_at' => now(),
            'provider_message_id' => $response->json('message_id'),
            'error' => null,
            'metadata' => [...$message->metadata, 'rendered' => ['subject' => $subject, 'body' => $body]],
        ]);
    }

    private function sendEmail(CommunicationMessage $message, BridgeSettings $bridge, EmailChannel $sender, string $recipient, string $subject, string $body): void
    {
        $to = Addresses::email($recipient);
        if ($to === null) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'missing_destination']);

            return;
        }
        $subject = trim((string) preg_replace('/\s+/u', ' ', $subject));
        $problem = match (true) {
            $subject === '' => 'La plantilla de correo no tiene asunto. Escríbelo en Comunicaciones → Plantillas.',
            trim($body) === '' => 'El correo quedó vacío con los datos de este cliente.',
            mb_strlen($body) > BridgeEmails::MAX_TEXT => 'El correo es demasiado largo para Bridge.',
            default => null,
        };
        if ($problem !== null) {
            $message->update(['status' => 'failed', 'error' => $problem]);

            return;
        }

        try {
            $message->update((new BridgeEmails(BridgeClient::forSettings($bridge)))->send($message, $sender, $to, $subject, $body));
        } catch (BridgeError $error) {
            $message->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 2000)]);
            // No answer from Bridge: the queue repeats the same request, which cannot duplicate the email.
            if ($error->httpStatus >= 500) {
                throw $error;
            }
        }
    }

    /** @param  array<string, string>  $values */
    private function sendThroughBridge(CommunicationMessage $message, BridgeSettings $bridge, CommunicationTemplate $template, string $recipient, TemplateRenderer $renderer, array $values, string $body): void
    {
        $phone = Addresses::phone($recipient);
        if ($phone === null) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'missing_destination']);

            return;
        }
        $parameters = [];
        $missing = [];
        foreach ((array) ($template->bridge['variables'] ?? []) as $name => $key) {
            $parameters[$name] = trim($renderer->render('{{ '.$key.' }}', $values));
            if ($parameters[$name] === '') {
                $missing[] = $name;
            }
        }
        // Meta rejects empty parameters: better a clear failure the team can fix than a garbled message.
        if ($missing !== []) {
            $message->update(['status' => 'failed', 'error' => 'El cliente no tiene datos para la variable '.implode(', ', $missing).' de la plantilla de Bridge.']);

            return;
        }

        try {
            $id = (new BridgeMessages(BridgeClient::forSettings($bridge)))->send($template, $phone, $parameters);
        } catch (BridgeError $error) {
            // Not retried on its own: Bridge may have taken a message whose answer was lost, and a
            // second send would reach the customer twice. The team retries it from the history.
            $message->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 2000)]);

            return;
        } catch (Throwable $error) {
            $message->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 2000)]);

            throw $error;
        }

        $message->update([
            'status' => 'sent',
            'sent_at' => now(),
            'provider_message_id' => $id,
            'error' => null,
            'metadata' => [...$message->metadata, 'provider' => 'bridge', 'rendered' => ['subject' => null, 'body' => $body]],
        ]);
    }

    public function failed(?Throwable $error): void
    {
        CommunicationMessage::query()->whereKey($this->messageId)->whereNotIn('status', CommunicationMessage::FINAL)
            ->update(['status' => 'failed', 'error' => mb_substr($error?->getMessage() ?? 'Error de envío.', 0, 2000)]);
    }

    /** @return array<string, mixed>|null the update that stops the delivery, or null to send */
    private function check(CommunicationMessage $message, CommunicationSettings $settings, SendingRules $rules, ?BridgeSettings $bridge): ?array
    {
        if ($message->journey !== null && (! $message->journey->is_active || ! $message->template?->is_active)) {
            return ['status' => 'suppressed', 'suppression_reason' => 'journey_or_template_paused'];
        }
        if (! $settings->enabled) {
            return ['status' => 'scheduled', 'error' => null];
        }
        if ($settings->testMode) {
            return ['status' => 'simulated', 'error' => null];
        }
        if ($message->contact_id === null || ! $rules->hasConsent($message->contact_id, $message->channel)) {
            return ['status' => 'suppressed', 'suppression_reason' => 'consent_withdrawn'];
        }
        if ($message->product_id !== null && $rules->purchasedSince($message->account_id, $message->product_id, $message->anchor_order_at)) {
            return ['status' => 'suppressed', 'suppression_reason' => 'purchase_after_anchor'];
        }
        if ($rules->recentCount($message->contact_id, $message->channel, except: $message->id, statuses: ['sent', 'delivered', 'replied']) >= $settings->weeklyCap) {
            return ['status' => 'suppressed', 'suppression_reason' => 'frequency_cap'];
        }
        if ($bridge !== null && $message->channel === 'email') {
            return null;
        }
        if ($bridge !== null) {
            return $message->template === null || empty($message->template->bridge)
                ? ['status' => 'failed', 'error' => 'La plantilla de WhatsApp no está vinculada a una plantilla aprobada de Bridge. Edítala en Comunicaciones → Plantillas.']
                : null;
        }
        if (! $settings->gatewayConfigured()) {
            return ['status' => 'failed', 'error' => $message->channel === 'email'
                ? 'Falta por dónde enviar los correos: elige el remitente por defecto en Comunicaciones → Configuración → Bridge y remitentes.'
                : 'Falta configurar el gateway de comunicaciones del tenant.'];
        }

        return null;
    }
}
