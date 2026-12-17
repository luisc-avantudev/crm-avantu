<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeMessages;
use App\Domain\Communications\Bridge\WhatsAppTemplate;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Communications\Models\WhatsAppTemplateVariables;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Communications\Templates\TemplateVariables;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** @tags Comunicaciones */
class CommunicationTemplateController extends Controller
{
    use GuardsCommunications;

    /** @return LengthAwarePaginator<int, CommunicationTemplate> */
    public function index(): LengthAwarePaginator
    {
        $this->guard();

        return CommunicationTemplate::query()->orderBy('name')->paginate(100);
    }

    /** Variables a template can use for this tenant, with their labels. */
    public function variables(TemplateVariables $variables): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $variables->catalog()]);
    }

    public function store(Request $request, TemplateVariables $variables): JsonResponse
    {
        $this->guard(manage: true);

        return response()->json(['data' => CommunicationTemplate::query()->create($this->validated($request, $variables))], 201);
    }

    public function update(Request $request, CommunicationTemplate $template, TemplateVariables $variables): JsonResponse
    {
        $this->guard(manage: true);
        $template->update($this->validated($request, $variables, $template));

        return response()->json(['data' => $template->refresh()]);
    }

    /** Templates are deactivated, never deleted: sent messages keep pointing to them. */
    public function destroy(CommunicationTemplate $template): Response
    {
        $this->guard(manage: true);
        $template->update(['is_active' => false]);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, TemplateVariables $variables, ?CommunicationTemplate $template = null): array
    {
        $required = $template === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'key' => [$required, 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/',
                Rule::unique('communication_templates', 'key')->where('tenant_id', app(TenantContext::class)->id())->ignore($template?->id)],
            'name' => [$required, 'string', 'max:160'],
            'channel' => [$required, Rule::in(CommunicationSettings::CHANNELS)],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body' => [$required === 'required' ? 'required_without:bridge' : 'sometimes', 'nullable', 'string', 'max:20000'],
            'is_active' => ['sometimes', 'boolean'],
            // WhatsApp only: the Meta-approved Bridge template this journey message is sent with.
            'bridge' => ['sometimes', 'nullable', 'array'],
            'bridge.phone_number_id' => ['required_with:bridge', 'string', 'regex:/^[0-9]{1,40}$/'],
            'bridge.template_id' => ['nullable', 'string', 'max:120'],
            'bridge.template_name' => ['required_with:bridge', 'string', 'max:512'],
            'bridge.language' => ['required_with:bridge', 'string', 'max:20'],
            'bridge.header_text' => ['nullable', 'string', 'max:1000'],
            'bridge.body' => ['required_with:bridge', 'string', 'max:4096'],
            'bridge.variables' => ['sometimes', 'array'],
            'bridge.variables.*' => ['string', 'max:120'],
        ]);
        if (! empty($data['bridge'])) {
            $data = $this->withBridge($data, $variables, $template);
        }
        foreach (['subject', 'body'] as $field) {
            $unknown = $variables->unknown((string) ($data[$field] ?? ''));
            if ($unknown !== []) {
                throw ValidationException::withMessages([$field => 'Variables no disponibles: '.implode(', ', $unknown)]);
            }
        }

        return $data;
    }

    /**
     * Checks the link to a Bridge template and writes the CRM body from Bridge's
     * text, so the history shows what the customer gets.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withBridge(array $data, TemplateVariables $variables, ?CommunicationTemplate $template): array
    {
        if (($data['channel'] ?? $template?->channel) !== 'whatsapp') {
            throw ValidationException::withMessages(['bridge' => 'Solo las plantillas de WhatsApp se vinculan a una plantilla de Bridge.']);
        }
        $bridge = $data['bridge'];
        $names = WhatsAppTemplate::variables(((string) ($bridge['header_text'] ?? '')).' '.$bridge['body']);
        $mapping = array_filter(array_map(fn ($key): string => TemplateVariables::canonical((string) $key), (array) ($bridge['variables'] ?? [])), fn (string $key): bool => $key !== '');
        $templateId = isset($bridge['template_id']) ? (string) $bridge['template_id'] : null;
        // What was saved for this template (by another journey or a campaign) fills the rest.
        $mapping += WhatsAppTemplateVariables::of($templateId);
        $known = array_column($variables->catalog(), 'key');
        $errors = [];
        foreach ($names as $name) {
            // A Bridge variable named like a CRM short name ({{nombre}}) fills itself.
            if (! isset($mapping[$name]) && isset(TemplateVariables::SHORT_NAMES[$name])) {
                $mapping[$name] = TemplateVariables::SHORT_NAMES[$name];
            }
            if (! in_array($mapping[$name] ?? null, $known, true)) {
                $errors["bridge.variables.{$name}"] = "Elige qué dato del CRM llena la variable {$name}.";
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $mapping = array_intersect_key($mapping, array_flip($names));
        $data['bridge'] = [
            'phone_number_id' => (string) $bridge['phone_number_id'],
            'template_id' => isset($bridge['template_id']) ? (string) $bridge['template_id'] : null,
            'template_name' => (string) $bridge['template_name'],
            'language' => (string) $bridge['language'],
            'header_text' => filled($bridge['header_text'] ?? null) ? (string) $bridge['header_text'] : null,
            'body' => (string) $bridge['body'],
            'variables' => $mapping,
        ];
        if ($templateId !== null) {
            WhatsAppTemplateVariables::remember(
                ['phone_number_id' => $data['bridge']['phone_number_id'], 'template_id' => $templateId, 'template_name' => $data['bridge']['template_name'], 'language' => $data['bridge']['language']],
                $mapping,
            );
        }
        $header = $data['bridge']['header_text'];
        $data['body'] = ($header !== null ? BridgeMessages::crmBody($header, $mapping)."\n\n" : '').BridgeMessages::crmBody($data['bridge']['body'], $mapping);
        $data['subject'] = null;

        return $data;
    }
}
