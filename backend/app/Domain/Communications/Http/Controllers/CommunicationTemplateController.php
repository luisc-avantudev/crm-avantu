<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Models\CommunicationTemplate;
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
            'body' => [$required, 'string', 'max:20000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        foreach (['subject', 'body'] as $field) {
            $unknown = $variables->unknown((string) ($data[$field] ?? ''));
            if ($unknown !== []) {
                throw ValidationException::withMessages([$field => 'Variables no disponibles: '.implode(', ', $unknown)]);
            }
        }

        return $data;
    }
}
