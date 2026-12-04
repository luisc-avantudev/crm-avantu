<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Communications\Jobs\DeliverCommunicationMessage;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

class CommunicationController extends Controller
{
    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }

    public function templates()
    {
        $this->guard();

        return CommunicationTemplate::query()->orderBy('name')->paginate(50);
    }

    public function storeTemplate(Request $request)
    {
        $this->guard(true);
        $data = $this->templateData($request);

        return response()->json(['data' => CommunicationTemplate::query()->create($data)], 201);
    }

    public function updateTemplate(Request $request, CommunicationTemplate $template)
    {
        $this->guard(true);
        $template->update($this->templateData($request, true));

        return response()->json(['data' => $template->refresh()]);
    }

    public function deleteTemplate(CommunicationTemplate $template)
    {
        $this->guard(true);
        $template->update(['is_active' => false]);

        return response()->noContent();
    }

    public function journeys()
    {
        $this->guard();

        return CommunicationJourney::query()->with('template:id,name,channel')->orderBy('name')->paginate(50);
    }

    public function storeJourney(Request $request)
    {
        $this->guard(true);
        $data = $this->journeyData($request);

        return response()->json(['data' => CommunicationJourney::query()->create($data)], 201);
    }

    public function updateJourney(Request $request, CommunicationJourney $journey)
    {
        $this->guard(true);
        $journey->update($this->journeyData($request, true));

        return response()->json(['data' => $journey->refresh()->load('template:id,name,channel')]);
    }

    public function deleteJourney(CommunicationJourney $journey)
    {
        $this->guard(true);
        $journey->update(['is_active' => false]);

        return response()->noContent();
    }

    public function preview(CommunicationJourney $journey)
    {
        $this->guard(true);
        $journey->load('template');
        $values = ['account.name' => 'Cuenta de ejemplo', 'account.email' => 'cliente@example.com', 'account.phone' => '+57 300 000 0000', 'contact.first_name' => 'Andrea', 'contact.last_name' => 'Ejemplo', 'contact.email' => 'andrea@example.com', 'contact.phone' => '+57 300 000 0000', 'product.name' => 'Producto de prueba', 'product.presentation' => 'Presentación demo', 'next_purchase_date' => now()->addDays((int) $journey->offset_days)->format('Y-m-d')];
        $render = fn (?string $text) => preg_replace_callback('/{{\s*([a-z_.]+)\s*}}/', fn ($m) => $values[$m[1]] ?? '', (string) $text) ?? '';

        return response()->json(['data' => ['channel' => $journey->channel, 'subject' => $render($journey->template?->subject), 'body' => $render($journey->template?->body), 'test_data' => true]]);
    }

    public function messages(Request $request)
    {
        $this->guard();
        $data = $request->validate(['status' => ['sometimes', Rule::in(['scheduled', 'simulated', 'queued', 'sent', 'delivered', 'replied', 'suppressed', 'failed'])], 'channel' => ['sometimes', Rule::in(['email', 'sms', 'whatsapp'])]]);
        $q = CommunicationMessage::query()->with(['account:id,name', 'contact:id,first_name,last_name', 'journey:id,name', 'product:id,name'])->orderByDesc('created_at');
        if (isset($data['status'])) {
            $q->where('status', $data['status']);
        }if (isset($data['channel'])) {
            $q->where('channel', $data['channel']);
        }

return $q->paginate(50);
    }

    public function dispatchDue()
    {
        $this->guard(true);
        $queued = app(MaterializeDueJourneys::class)->handle();

        return response()->json(['data' => ['queued' => $queued]]);
    }

    public function retry(CommunicationMessage $message)
    {
        $this->guard(true);
        if ($message->status !== 'failed') {
            throw ValidationException::withMessages(['message' => 'Solo se pueden reintentar mensajes fallidos.']);
        }$tenant = app(TenantContext::class)->getOrFail();
        $communications = ($tenant->settings ?? [])['communications'] ?? [];
        if (empty($communications['enabled']) || ! empty($communications['test_mode']) || empty($communications['gateway']['endpoint']) || empty($communications['gateway']['token'])) {
            throw ValidationException::withMessages(['gateway' => 'Desactiva el modo de prueba y configura el gateway antes de reintentar.']);
        }$message->update(['status' => 'queued', 'error' => null]);
        DeliverCommunicationMessage::dispatch((int) $tenant->getKey(), (int) $message->getKey(), (int) $message->contact_id, $message->channel);

        return response()->json(['data' => $message->refresh()]);
    }

    public function settings(Request $request)
    {
        $this->guard();
        $tenant = app(TenantContext::class)->getOrFail();
        $current = ($tenant->settings ?? [])['communications'] ?? [];
        if ($request->isMethod('get')) {
            return response()->json(['data' => ['enabled' => (bool) ($current['enabled'] ?? false), 'test_mode' => (bool) ($current['test_mode'] ?? true), 'weekly_frequency_cap' => (int) ($current['weekly_frequency_cap'] ?? 3), 'gateway_configured' => ! empty($current['gateway']['endpoint']) && ! empty($current['gateway']['token']), 'gateway_endpoint' => $current['gateway']['endpoint'] ?? null, 'from' => $current['gateway']['from'] ?? null]]);
        }$this->guard(true);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'test_mode' => ['required', 'boolean'], 'weekly_frequency_cap' => ['required', 'integer', 'min:1', 'max:20'], 'gateway.endpoint' => ['nullable', 'url', 'starts_with:https://', 'max:2048'], 'gateway.token' => ['nullable', 'string', 'max:2048'], 'gateway.from' => ['nullable', 'string', 'max:255']]);
        $gateway = $current['gateway'] ?? [];
        $inputGateway = $data['gateway'] ?? [];
        foreach (['endpoint', 'token', 'from'] as $key) {
            if (isset($inputGateway[$key]) && $inputGateway[$key] !== '') {
                $gateway[$key] = $inputGateway[$key];
            }
        }if ($data['enabled'] && ! $data['test_mode'] && (empty($gateway['endpoint']) || empty($gateway['token']))) {
            throw ValidationException::withMessages(['enabled' => 'Configura el endpoint y token del gateway antes de activar los envíos.']);
        }$settings = $tenant->settings ?? [];
        $settings['communications'] = ['enabled' => $data['enabled'], 'test_mode' => $data['test_mode'], 'weekly_frequency_cap' => $data['weekly_frequency_cap'], 'gateway' => $gateway];
        $tenant->settings = $settings;
        $tenant->save();

        return response()->json(['data' => ['enabled' => $data['enabled'], 'test_mode' => $data['test_mode'], 'weekly_frequency_cap' => $data['weekly_frequency_cap'], 'gateway_configured' => ! empty($gateway['endpoint']) && ! empty($gateway['token']), 'gateway_endpoint' => $gateway['endpoint'] ?? null, 'from' => $gateway['from'] ?? null]]);
    }

    public function rotateWebhookSecret()
    {
        $this->guard(true);
        $tenant = app(TenantContext::class)->getOrFail();
        $settings = $tenant->settings ?? [];
        $communications = $settings['communications'] ?? [];
        $communications['gateway']['webhook_secret'] = Str::random(64);
        $settings['communications'] = $communications;
        $tenant->settings = $settings;
        $tenant->save();

        return response()->json(['data' => ['webhook_secret' => $communications['gateway']['webhook_secret']]]);
    }

    private function templateData(Request $request, bool $partial = false): array
    {
        $tenantId = app(TenantContext::class)->id();
        $template = $request->route('template');
        $unique = Rule::unique('communication_templates', 'key')->where('tenant_id', $tenantId);
        if ($template instanceof CommunicationTemplate) {
            $unique->ignore($template->id);
        }$keyRules = [$partial ? 'sometimes' : 'required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', $unique];
        $data = $request->validate(['key' => $keyRules, 'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:160'], 'channel' => [$partial ? 'sometimes' : 'required', Rule::in(['email', 'sms', 'whatsapp'])], 'subject' => ['sometimes', 'nullable', 'string', 'max:255'], 'body' => [$partial ? 'sometimes' : 'required', 'string', 'max:20000'], 'is_active' => ['sometimes', 'boolean']]);
        if (isset($data['body'])) {
            $this->validateVariables($data['body']);
        }if (isset($data['subject'])) {
            $this->validateVariables($data['subject']);
        }

return $data;
    }

    private function journeyData(Request $request, bool $partial = false): array
    {
        $tenantId = app(TenantContext::class)->id();
        $journey = $request->route('journey');
        $templateId = $request->input('template_id', $journey instanceof CommunicationJourney ? $journey->template_id : null);
        $unique = Rule::unique('communication_journeys', 'key')->where('tenant_id', $tenantId);
        if ($journey instanceof CommunicationJourney) {
            $unique->ignore($journey->id);
        }$data = $request->validate(['template_id' => [$partial ? 'sometimes' : 'required', 'integer', Rule::exists('communication_templates', 'id')->where('tenant_id', $tenantId)], 'key' => [$partial ? 'sometimes' : 'required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', $unique], 'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:160'], 'channel' => [$partial ? 'sometimes' : 'required', Rule::in(['email', 'sms', 'whatsapp'])], 'anchor' => ['sometimes', Rule::in(['next_estimated_at', 'reminder_at'])], 'offset_days' => ['sometimes', 'integer', 'min:-60', 'max:60'], 'is_active' => ['sometimes', 'boolean'], 'settings' => ['sometimes', 'array']]);
        $template = CommunicationTemplate::query()->find($templateId);
        if ($template && isset($data['channel']) && $template->channel !== $data['channel']) {
            throw ValidationException::withMessages(['channel' => 'El canal debe coincidir con el de la plantilla.']);
        }if ($template && isset($data['template_id']) && ! isset($data['channel'])) {
            $data['channel'] = $template->channel;
        }

return $data;
    }

    private function validateVariables(string $text): void
    {
        $allowed = ['account.name', 'account.email', 'account.phone', 'contact.first_name', 'contact.last_name', 'contact.email', 'contact.phone', 'product.name', 'product.presentation', 'next_purchase_date'];
        preg_match_all('/{{\s*([a-z_.]+)\s*}}/', $text, $matches);
        $unknown = array_diff($matches[1], $allowed);
        if ($unknown) {
            throw ValidationException::withMessages(['body' => 'Variables no disponibles: '.implode(', ',$unknown)]);
        }
    }
}
