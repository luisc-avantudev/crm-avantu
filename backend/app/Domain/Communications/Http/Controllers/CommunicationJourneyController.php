<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Analytics\Support\Holdout;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Communications\Templates\TemplateRenderer;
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
class CommunicationJourneyController extends Controller
{
    use GuardsCommunications;

    /** @return LengthAwarePaginator<int, CommunicationJourney> */
    public function index(): LengthAwarePaginator
    {
        $this->guard();

        return CommunicationJourney::query()->with('template:id,name,channel')->orderBy('name')->paginate(100);
    }

    public function store(Request $request): JsonResponse
    {
        $this->guard(manage: true);

        return response()->json(['data' => CommunicationJourney::query()->create($this->validated($request))->load('template:id,name,channel')], 201);
    }

    public function update(Request $request, CommunicationJourney $journey): JsonResponse
    {
        $this->guard(manage: true);
        $journey->update($this->validated($request, $journey));

        return response()->json(['data' => $journey->refresh()->load('template:id,name,channel')]);
    }

    /** Journeys are paused, never deleted: their messages stay in the log. */
    public function destroy(CommunicationJourney $journey): Response
    {
        $this->guard(manage: true);
        $journey->update(['is_active' => false]);

        return response()->noContent();
    }

    /** Renders the journey's template with fictitious data: a preview never exposes a customer. */
    public function preview(CommunicationJourney $journey, TemplateRenderer $renderer, TemplateVariables $variables): JsonResponse
    {
        $this->guard();
        $values = $renderer->sampleValues($variables);
        $template = $journey->template;

        return response()->json(['data' => [
            'channel' => $journey->channel,
            'subject' => $renderer->render($template?->subject, $values),
            'body' => $renderer->render($template?->body, $values),
            'test_data' => true,
        ]]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?CommunicationJourney $journey = null): array
    {
        $tenantId = app(TenantContext::class)->id();
        $required = $journey === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'template_id' => [$required, 'integer', Rule::exists('communication_templates', 'id')->where('tenant_id', $tenantId)],
            'key' => [$required, 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/',
                Rule::unique('communication_journeys', 'key')->where('tenant_id', $tenantId)->ignore($journey?->id)],
            'name' => [$required, 'string', 'max:160'],
            'channel' => ['sometimes', Rule::in(CommunicationSettings::CHANNELS)],
            'anchor' => ['sometimes', Rule::in(CommunicationJourney::ANCHORS)],
            'offset_days' => ['sometimes', 'integer', 'min:-60', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
            'segment_id' => ['sometimes', 'nullable', 'integer', Rule::exists('segments', 'id')->where('tenant_id', $tenantId)],
            // Phase 7: control group and conversion window used by analytics.
            'holdout_percent' => ['sometimes', 'integer', 'min:0', 'max:'.Holdout::MAX_PERCENT],
            'conversion_window_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        $template = CommunicationTemplate::query()->whereKey($data['template_id'] ?? $journey?->template_id)->first();
        if ($template !== null) {
            if (isset($data['channel']) && $data['channel'] !== $template->channel) {
                throw ValidationException::withMessages(['channel' => 'El canal debe coincidir con el de la plantilla.']);
            }
            $data['channel'] = $template->channel;
        }
        $settings = $journey->settings ?? [];
        foreach (['segment_id', 'holdout_percent', 'conversion_window_days'] as $key) {
            if (array_key_exists($key, $data)) {
                $settings[$key] = $data[$key];
                unset($data[$key]);
            }
        }
        if ($settings !== ($journey->settings ?? [])) {
            $data['settings'] = $settings;
        }

        return $data;
    }
}
