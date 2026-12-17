<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\WhatsAppTemplate;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Http\Requests\BridgeTemplateRequest;
use App\Domain\Communications\Models\WhatsAppTemplateVariables;
use App\Domain\Communications\Templates\TemplateVariables;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp templates of the company's lines, managed in Meta through Bridge.
 * Bridge is the source of truth; the CRM stores none. Creating, editing and
 * deleting are background jobs in Bridge: the answer is a job to follow.
 *
 * @tags Comunicaciones
 */
class BridgeTemplateController extends Controller
{
    use GuardsCommunications;

    private const LINE = ['required', 'string', 'regex:/^[0-9]{1,40}$/'];

    public function index(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard();
        $data = $request->validate([
            'phone_number_id' => self::LINE,
            'name' => ['nullable', 'string', 'max:512'],
            'status' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'integer', 'min:1'],
            'refresh' => ['nullable', 'boolean'],
        ]);
        $json = $this->client($context)->get('/templates', [
            'phone_number_id' => $data['phone_number_id'],
            'name' => $data['name'] ?? null,
            'status' => $data['status'] ?? null,
            'page' => $data['page'] ?? 1,
            'limit' => 100,
            // Bridge refreshes its cache from Meta by default; the CRM asks for it only when the user does.
            'refresh' => ($data['refresh'] ?? false) ? 'true' : 'false',
        ]);
        $rows = $json['items'] ?? $json['data'] ?? $json['templates'] ?? (array_is_list($json) ? $json : []);
        $job = $json['sync'] ?? $json['sync_job'] ?? null;

        return response()->json([
            'data' => array_values(array_map(WhatsAppTemplate::present(...), array_filter(is_array($rows) ? $rows : [], 'is_array'))),
            'meta' => [
                'page' => (int) ($json['page'] ?? ($data['page'] ?? 1)),
                'has_more' => isset($json['pages'], $json['page']) ? (int) $json['page'] < (int) $json['pages'] : (bool) ($json['has_more'] ?? false),
                'sync_job' => is_array($job) ? WhatsAppTemplate::job($job) : null,
            ],
        ]);
    }

    public function show(Request $request, TenantContext $context, string $template): JsonResponse
    {
        $this->guard();
        $data = $request->validate(['phone_number_id' => self::LINE]);
        $json = $this->client($context)->get('/templates/'.$template, ['phone_number_id' => $data['phone_number_id']]);

        return response()->json(['data' => WhatsAppTemplate::present((array) ($json['item'] ?? $json['data'] ?? $json))]);
    }

    /** Sends the template to Meta for review. Returns the Bridge job that creates it. */
    public function store(BridgeTemplateRequest $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $json = $this->client($context)->post('/templates', ['phone_number_id' => $request->validated('phone_number_id'), 'template' => $request->template()]);

        return response()->json(['data' => WhatsAppTemplate::job((array) ($json['item'] ?? $json['job'] ?? $json))], 202);
    }

    /** Name and language stay; Meta decides whether the change needs a new review. */
    public function update(BridgeTemplateRequest $request, TenantContext $context, string $template): JsonResponse
    {
        $this->guard(manage: true);
        $json = $this->client($context)->patch('/templates/'.$template, ['phone_number_id' => $request->validated('phone_number_id'), 'template' => $request->template()]);

        return response()->json(['data' => WhatsAppTemplate::job((array) ($json['item'] ?? $json))], 202);
    }

    public function destroy(Request $request, TenantContext $context, string $template): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate(['phone_number_id' => self::LINE]);
        $json = $this->client($context)->delete('/templates/'.$template, ['phone_number_id' => $data['phone_number_id'], 'confirm' => 'true']);

        return response()->json(['data' => WhatsAppTemplate::job((array) ($json['item'] ?? $json))], 202);
    }

    /** Uploads a sample file for a media header and returns Meta's handle. */
    public function sample(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'phone_number_id' => self::LINE,
            'format' => ['required', Rule::in(['IMAGE', 'VIDEO', 'DOCUMENT'])],
            'file' => ['required', 'file', 'max:16384', match ($request->input('format')) {
                'IMAGE' => 'mimetypes:image/jpeg,image/png',
                'VIDEO' => 'mimetypes:video/mp4',
                default => 'mimetypes:application/pdf',
            }],
        ], [], ['file' => 'archivo']);
        $file = $request->file('file');
        $json = $this->client($context)->upload('/templates/sample', [
            'phone_number_id' => $data['phone_number_id'],
            'format' => $data['format'],
        ], (string) $file->get(), $file->getClientOriginalName());

        return response()->json(['data' => ['handle' => (string) ($json['handle'] ?? '')]]);
    }

    /** Which CRM variable fills each variable of the template, as saved for journeys and campaigns. */
    public function variables(string $template): JsonResponse
    {
        $this->guard();
        $saved = WhatsAppTemplateVariables::query()->where('template_id', $template)->first();

        return response()->json(['data' => ['template_id' => $template, 'variables' => (object) ($saved->variables ?? [])]]);
    }

    /**
     * Saves which CRM variable fills each variable of the template. Journeys that link it
     * start from these, and campaigns that send it fill each one from its CSV column.
     */
    public function saveVariables(Request $request, TemplateVariables $catalog, string $template): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'phone_number_id' => self::LINE,
            'template_name' => ['required', 'string', 'max:255'],
            'language' => ['required', 'string', 'max:20'],
            'variables' => ['present', 'array'],
            'variables.*' => ['nullable', 'string', 'max:120'],
        ]);
        $known = array_column($catalog->catalog(), 'key');
        foreach ((array) $data['variables'] as $name => $key) {
            if (! is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                throw ValidationException::withMessages(['variables' => "La variable {$name} no es una variable de Meta válida."]);
            }
            if (filled($key) && ! in_array(TemplateVariables::canonical((string) $key), $known, true)) {
                throw ValidationException::withMessages(["variables.{$name}" => "Elige qué dato del CRM llena la variable {$name}."]);
            }
        }
        $saved = WhatsAppTemplateVariables::remember(
            ['phone_number_id' => $data['phone_number_id'], 'template_id' => $template, 'template_name' => $data['template_name'], 'language' => $data['language']],
            array_map(fn ($key): string => (string) $key, (array) $data['variables']),
        );

        return response()->json(['data' => ['template_id' => $template, 'variables' => (object) $saved->variables]]);
    }

    /** State of a Bridge job (template create, edit, delete or sync). */
    public function job(TenantContext $context, string $job): JsonResponse
    {
        $this->guard();
        $json = $this->client($context)->get('/meta-management-jobs/'.$job);

        return response()->json(['data' => WhatsAppTemplate::job((array) ($json['item'] ?? $json['data'] ?? $json))]);
    }

    private function client(TenantContext $context): BridgeClient
    {
        return BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()));
    }
}
