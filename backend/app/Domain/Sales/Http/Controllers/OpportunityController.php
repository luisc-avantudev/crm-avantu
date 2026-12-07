<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Accounts\Models\Contact;
use App\Domain\Sales\Actions\EnsureDefaultPipeline;
use App\Domain\Sales\Actions\GenerateRepurchaseOpportunities;
use App\Domain\Sales\Actions\MoveOpportunity;
use App\Domain\Sales\Actions\RecordSalesActivity;
use App\Domain\Sales\Http\Concerns\GuardsSales;
use App\Domain\Sales\Http\Requests\MoveOpportunityRequest;
use App\Domain\Sales\Http\Requests\OpportunityRequest;
use App\Domain\Sales\Http\Resources\OpportunityResource;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Sales\Models\SalesStage;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Opportunities: the board (open ones of a pipeline plus the recently
 * closed), create, edit, move between stages, won and lost.
 *
 * @tags Ventas B2B
 */
class OpportunityController extends Controller
{
    use GuardsSales;

    private const WITH = ['account:id,name,type', 'contact:id,first_name,last_name,email', 'stage', 'owner:id,name'];

    public function index(Request $request, EnsureDefaultPipeline $default): AnonymousResourceCollection
    {
        $this->guard();
        $filters = $request->validate([
            'pipeline_id' => ['sometimes', 'integer', 'min:1'],
            'owner_id' => ['sometimes', 'integer', 'min:1'],
            'account_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['open', 'won', 'lost', 'all'])],
            'closed_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'search' => ['sometimes', 'string', 'max:160'],
        ]);
        $pipelineId = $filters['pipeline_id'] ?? (isset($filters['account_id']) ? null : $default->handle()->id);
        $status = $filters['status'] ?? 'board';
        $closedDays = (int) ($filters['closed_days'] ?? 30);

        $opportunities = Opportunity::query()->with(self::WITH)
            ->when($pipelineId, fn ($query, int $pipeline) => $query->where('pipeline_id', $pipeline))
            ->when($filters['owner_id'] ?? null, fn ($query, int $owner) => $query->where('owner_id', $owner))
            ->when($filters['account_id'] ?? null, fn ($query, int $account) => $query->where('account_id', $account))
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($search)).'%';
                $query->where(fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereHas('account', fn ($account) => $account->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->when($status === 'board', fn ($query) => $query->where(fn ($query) => $query->where('status', 'open')->orWhere('closed_at', '>=', now()->subDays($closedDays))))
            ->when(in_array($status, ['open', 'won', 'lost'], true), fn ($query) => $query->where('status', $status))
            ->orderBy('position')->orderByDesc('amount')->orderBy('id')
            ->limit(1000)->get();

        return OpportunityResource::collection($opportunities);
    }

    public function show(int $opportunity): OpportunityResource
    {
        $this->guard();

        return new OpportunityResource(Opportunity::query()->with([...self::WITH, 'quotes'])->findOrFail($opportunity));
    }

    public function store(OpportunityRequest $request, EnsureDefaultPipeline $default, TenantContext $context, RecordSalesActivity $activity): JsonResponse
    {
        $data = $request->validated();
        $pipeline = isset($data['pipeline_id']) ? SalesPipeline::query()->findOrFail((int) $data['pipeline_id']) : $default->handle();
        $stage = isset($data['stage_id']) ? SalesStage::query()->where('pipeline_id', $pipeline->id)->findOrFail((int) $data['stage_id']) : $pipeline->firstOpenStage();
        if ($stage === null || $stage->kind !== SalesStage::OPEN) {
            throw ValidationException::withMessages(['stage_id' => 'Una oportunidad nueva empieza en una etapa abierta.']);
        }
        $this->checkContact($data);

        $opportunity = Opportunity::query()->create([
            ...collect($data)->only(['name', 'account_id', 'contact_id', 'amount', 'expected_close_date', 'notes'])->all(),
            'owner_id' => array_key_exists('owner_id', $data) ? $data['owner_id'] : $request->user()?->getKey(),
            'pipeline_id' => $pipeline->id,
            'stage_id' => $stage->id,
            'status' => 'open',
            'currency' => $context->getOrFail()->currency,
            'stage_changed_at' => now(),
            'source' => 'manual',
            'position' => (int) Opportunity::query()->where('stage_id', $stage->id)->max('position') + 1,
        ]);
        $activity->handle($opportunity->account_id, "Oportunidad creada: {$opportunity->name}");

        return (new OpportunityResource($opportunity->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function update(OpportunityRequest $request, int $opportunity, MoveOpportunity $move): OpportunityResource
    {
        $record = Opportunity::query()->findOrFail($opportunity);
        $data = $request->validated();
        $this->checkContact([...['account_id' => $record->account_id], ...$data]);
        if (isset($data['pipeline_id']) && (int) $data['pipeline_id'] !== $record->pipeline_id) {
            // Changing pipeline puts the opportunity in a stage of the same kind in the new one.
            $target = SalesPipeline::query()->findOrFail((int) $data['pipeline_id']);
            $stage = isset($data['stage_id']) ? SalesStage::query()->where('pipeline_id', $target->id)->findOrFail((int) $data['stage_id']) : ($target->stageOfKind($record->status) ?? $target->firstOpenStage());
            $record->pipeline_id = $target->id;
            $record->stage_id = $stage->id ?? $record->stage_id;
            $record->status = $stage->kind ?? $record->status;
            $record->stage_changed_at = now()->toImmutable();
        }

        DB::transaction(function () use ($record, $data, $move): void {
            $record->fill(collect($data)->only(['name', 'account_id', 'contact_id', 'owner_id', 'amount', 'expected_close_date', 'notes'])->all());
            if (array_key_exists('lost_reason', $data) && $record->status === SalesStage::LOST) {
                $record->lost_reason = $data['lost_reason'];
            }
            $record->save();
            if (isset($data['stage_id']) && (int) $data['stage_id'] !== $record->stage_id) {
                $move->handle($record, SalesStage::query()->findOrFail((int) $data['stage_id']), $data['lost_reason'] ?? null);
            }
        });

        return new OpportunityResource($record->refresh()->load(self::WITH));
    }

    /** Drag on the board: new stage and position. Losing requires lost_reason. */
    public function move(MoveOpportunityRequest $request, int $opportunity, MoveOpportunity $move): OpportunityResource
    {
        $record = Opportunity::query()->findOrFail($opportunity);
        $data = $request->validated();
        $stage = SalesStage::query()->findOrFail((int) $data['stage_id']);
        DB::transaction(function () use ($record, $stage, $data, $move): void {
            if (isset($data['position'])) {
                // Make room in the target column so the card lands where it was dropped.
                Opportunity::query()->where('stage_id', $stage->id)->whereKeyNot($record->id)->where('position', '>=', $data['position'])->increment('position');
            }
            $move->handle($record, $stage, $data['lost_reason'] ?? null, $data['position'] ?? null);
        });

        return new OpportunityResource($record->refresh()->load(self::WITH));
    }

    public function destroy(int $opportunity): Response
    {
        $this->guard(manage: true);
        Opportunity::query()->findOrFail($opportunity)->delete();

        return response()->noContent();
    }

    /** Runs the repurchase rule now (it also runs every morning). */
    public function generate(GenerateRepurchaseOpportunities $generate): JsonResponse
    {
        $this->guard(manage: true);

        return response()->json(['data' => ['created' => $generate->handle()]]);
    }

    /** @param array<string, mixed> $data */
    private function checkContact(array $data): void
    {
        if (isset($data['contact_id'], $data['account_id']) && ! Contact::query()->whereKey($data['contact_id'])->where('account_id', $data['account_id'])->exists()) {
            throw ValidationException::withMessages(['contact_id' => 'El contacto no pertenece a la cuenta.']);
        }
    }
}
