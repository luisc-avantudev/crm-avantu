<?php

namespace App\Domain\Communications\Jobs;

use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Throwable;

class DeliverCommunicationMessage implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 600];

    public function __construct(public int $tenantId, public int $messageId, public int $contactId, public string $channel) {}

    public function middleware(): array
    {
        return [new WithoutOverlapping('communications:'.$this->tenantId.':'.$this->contactId.':'.$this->channel)];
    }

    public function handle(TenantContext $context): void
    {
        if ($context->id() !== $this->tenantId) {
            $context->set(Tenant::query()->findOrFail($this->tenantId));
        }
        if (! Feature::active('b2c')) {
            return;
        }
        $message = CommunicationMessage::query()->with(['account', 'contact', 'template', 'product'])->findOrFail($this->messageId);
        if (in_array($message->status, ['sent', 'delivered', 'replied', 'suppressed'], true)) {
            return;
        }
        if (! $message->journey?->is_active || ! $message->template?->is_active) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'journey_or_template_paused']);

            return;
        }
        $tenant = $context->getOrFail();
        $config = ($tenant->settings ?? [])['communications'] ?? [];
        if (! (bool) ($config['enabled'] ?? false)) {
            $message->update(['status' => 'scheduled', 'error' => null]);

            return;
        }
        if ((bool) ($config['test_mode'] ?? true)) {
            $message->update(['status' => 'simulated', 'error' => null]);

            return;
        }
        $preference = ContactCommunicationPreference::query()->where('contact_id', $message->contact_id)->where('channel', $message->channel)->where('consent_status', 'granted')->where('is_allowed', true)->whereNotNull('consented_at')->whereNotNull('consent_source')->whereNotNull('legal_basis')->first();
        if (! $preference) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'consent_withdrawn']);

            return;
        }
        $purchased = DB::table('orders')->join('order_items', function ($join) {
            $join->on('order_items.tenant_id', '=', 'orders.tenant_id')->on('order_items.order_id', '=', 'orders.id');
        })->where('orders.tenant_id', $this->tenantId)->where('orders.account_id', $message->account_id)->where('orders.status', 'completed')->where('orders.occurred_at', '>', $message->anchor_order_at)->where('order_items.product_id', $message->product_id)->exists();
        if ($purchased) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'purchase_after_anchor']);

            return;
        }
        $weeklyCap = max(1, min(20, (int) (($tenant->settings ?? [])['communications']['weekly_frequency_cap'] ?? 3)));
        $recent = CommunicationMessage::query()->where('contact_id', $message->contact_id)->where('channel', $message->channel)->where('id', '!=', $message->id)->whereIn('status', ['sent', 'delivered', 'replied'])->where('created_at', '>=', now()->subDays(7))->count();
        if ($recent >= $weeklyCap) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'frequency_cap']);

            return;
        }
        $gateway = $config['gateway'] ?? [];
        if (empty($gateway['endpoint']) || empty($gateway['token'])) {
            throw new \RuntimeException('Falta configurar el gateway de comunicaciones del tenant.');
        }
        $recipient = in_array($message->channel, ['email']) ? $message->contact?->email : $message->contact?->phone;
        if (! $recipient) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'missing_destination']);

            return;
        }
        $values = ['account.name' => $message->account?->name ?? '', 'account.email' => $message->account?->email ?? '', 'account.phone' => $message->account?->phone ?? '',
            'contact.first_name' => $message->contact?->first_name ?? '', 'contact.last_name' => $message->contact?->last_name ?? '', 'contact.email' => $message->contact?->email ?? '', 'contact.phone' => $message->contact?->phone ?? '',
            'product.name' => $message->product?->name ?? '', 'product.presentation' => $message->product?->presentation ?? '', 'next_purchase_date' => $message->metadata['next_purchase_at'] ?? $message->scheduled_at?->format('Y-m-d') ?? ''];
        $body = preg_replace_callback('/{{\s*([a-z_.]+)\s*}}/', fn ($m) => $values[$m[1]] ?? '', (string) $message->template?->body) ?? '';
        $subject = preg_replace_callback('/{{\s*([a-z_.]+)\s*}}/', fn ($m) => $values[$m[1]] ?? '', (string) $message->template?->subject) ?? '';
        try {
            $response = Http::withToken($gateway['token'])->withHeaders(['Idempotency-Key' => $message->dedupe_key])->timeout(15)->post($gateway['endpoint'], ['channel' => $message->channel, 'to' => $recipient, 'from' => $gateway['from'] ?? null, 'subject' => $subject, 'body' => $body, 'idempotency_key' => $message->dedupe_key, 'metadata' => ['message_id' => $message->id, 'tenant_id' => $this->tenantId]]);
            $response->throw();
            $message->update(['status' => 'sent', 'sent_at' => now(), 'provider_message_id' => $response->json('message_id'), 'error' => null]);
        } catch (Throwable $error) {
            $message->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 2000)]);
            throw $error;
        }
    }

    public function failed(?Throwable $error): void
    {
        try {
            if (app(TenantContext::class)->id() !== $this->tenantId) {
                app(TenantContext::class)->set(Tenant::query()->findOrFail($this->tenantId));
            }CommunicationMessage::query()->whereKey($this->messageId)->whereNotIn('status', ['sent', 'suppressed'])->update(['status' => 'failed', 'error' => mb_substr($error?->getMessage() ?? 'Error de envío.',0,2000)]);
        } catch (Throwable) {
        }
    }
}
