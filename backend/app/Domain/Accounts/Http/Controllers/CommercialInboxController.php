<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Accounts\Commercial\InboxSettings;
use App\Domain\Accounts\Http\Resources\AccountActivityResource;
use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Laravel\Pennant\Feature;

/**
 * Advisors' inbox: follow-up tasks ordered by the account's priority score.
 *
 * @tags Bandeja comercial
 */
class CommercialInboxController extends Controller
{
    /**
     * What an advisor records after a contact. bought_elsewhere: the customer
     * already bought it from someone else (closes the product's other reminders,
     * and counts as a lost sale). postponed: the customer asked to be contacted
     * later; like follow_up, it needs a date and opens a new task for it.
     */
    public const OUTCOMES = ['contacted', 'no_answer', 'purchase', 'bought_elsewhere', 'postponed', 'follow_up', 'not_interested'];

    private const RELATIONS = ['account:id,name', 'actor:id,name', 'assignee:id,name', 'product:id,name', 'segment:id,name'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->guard();
        $filters = $request->validate([
            'queue' => ['sometimes', Rule::in(InboxSettings::QUEUES)],
            'assigned_to' => ['sometimes', 'integer', 'min:1'],
            'channel' => ['sometimes', Rule::in(InboxSettings::CHANNELS)],
            'product_id' => ['sometimes', 'integer', 'min:1'],
            'segment_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['open', 'overdue', 'completed', 'all'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $status = $filters['status'] ?? 'open';

        $query = AccountActivity::query()->where('type', 'task')
            ->with(self::RELATIONS)
            ->leftJoin('account_scores as scores', fn ($join) => $join->on('scores.account_id', '=', 'account_activities.account_id')->on('scores.tenant_id', '=', 'account_activities.tenant_id'))
            ->select('account_activities.*')
            ->selectRaw('COALESCE(scores.priority, 0) AS account_priority')
            ->when($filters['queue'] ?? null, fn ($q, string $queue) => $q->where('account_activities.queue', $queue))
            ->when($filters['assigned_to'] ?? null, fn ($q, int $user) => $q->where('account_activities.assigned_to', $user))
            ->when($filters['channel'] ?? null, fn ($q, string $channel) => $q->where('account_activities.channel', $channel))
            ->when($filters['product_id'] ?? null, fn ($q, int $product) => $q->where('account_activities.product_id', $product))
            ->when($filters['segment_id'] ?? null, fn ($q, int $segment) => $q->where('account_activities.segment_id', $segment));
        match ($status) {
            'open' => $query->whereNull('account_activities.completed_at'),
            'overdue' => $query->whereNull('account_activities.completed_at')->where('account_activities.due_at', '<', now()),
            'completed' => $query->whereNotNull('account_activities.completed_at'),
            default => null,
        };

        $tasks = $query->orderByRaw('COALESCE(scores.priority, 0) DESC')->orderBy('account_activities.due_at')->orderBy('account_activities.id')
            ->paginate($filters['per_page'] ?? 50);

        return AccountActivityResource::collection($tasks)->additional(['meta' => ['queues' => $this->openCounts()]]);
    }

    public function outcome(Request $request, int $activity): AccountActivityResource
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(self::OUTCOMES)],
            'outcome_note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'follow_up_at' => ['required_if:outcome,follow_up,postponed', 'nullable', 'date', 'after:now'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', $this->memberRule()],
            'channel' => ['sometimes', 'nullable', Rule::in(InboxSettings::CHANNELS)],
        ]);
        /** @var User $user */
        $user = $request->user();

        $record = DB::transaction(function () use ($activity, $data, $user): AccountActivity {
            $record = AccountActivity::query()->where('type', 'task')->lockForUpdate()->findOrFail($activity);
            abort_if($record->completed_at !== null, 409, 'Esta tarea ya fue completada.');
            $assignee = array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $record->assigned_to;
            $channel = $data['channel'] ?? $record->channel;

            $record->update([
                'outcome' => $data['outcome'], 'outcome_note' => $data['outcome_note'] ?? null, 'completed_at' => now(),
                'assigned_to' => $assignee, 'channel' => $channel,
            ]);
            if (in_array($data['outcome'], ['follow_up', 'postponed'], true)) {
                // A follow-up the advisor schedules, or the date the customer asked to be contacted again.
                AccountActivity::query()->create([
                    'account_id' => $record->account_id, 'actor_id' => $user->id, 'assigned_to' => $assignee,
                    'product_id' => $record->product_id, 'segment_id' => $record->segment_id, 'channel' => $channel, 'queue' => $record->queue,
                    'type' => 'task', 'title' => ($data['outcome'] === 'postponed' ? 'Aplazado por el cliente: ' : 'Seguimiento: ').$record->title, 'description' => $data['outcome_note'] ?? $record->description,
                    'occurred_at' => now(), 'due_at' => $data['follow_up_at'],
                ]);
            }
            if (in_array($data['outcome'], ['purchase', 'bought_elsewhere'], true)) {
                // Other reminders for the same product are no longer needed: the customer already has it.
                AccountActivity::query()->where('account_id', $record->account_id)->where('type', 'task')->whereNull('completed_at')
                    ->where('source_key', 'like', 'replenishment-cycle:%')
                    ->when($record->product_id !== null, fn ($q) => $q->where('product_id', $record->product_id))
                    ->update(['completed_at' => now(), 'outcome' => $data['outcome'], 'outcome_note' => $data['outcome'] === 'purchase'
                        ? 'Compra registrada durante el contacto.'
                        : 'El cliente compró en otro lugar.']);
            }

            return $record;
        });

        return new AccountActivityResource($record->refresh()->load(self::RELATIONS));
    }

    /** Runs the inbox rules now (they also run every day at 06:00). */
    public function generate(GenerateCommercialTasks $generate): JsonResponse
    {
        $this->guard(manage: true);

        return response()->json(['data' => ['created' => $generate->handle()]]);
    }

    public function settings(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard();
        $tenant = $context->getOrFail();
        if ($request->isMethod('get')) {
            return response()->json(['data' => InboxSettings::of($tenant)]);
        }
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $tenantId = $tenant->id;
        $data = $request->validate([
            'upcoming_replenishment.enabled' => ['required', 'boolean'],
            'upcoming_replenishment.days_ahead' => ['required', 'integer', 'min:0', 'max:60'],
            'overdue_repurchase.enabled' => ['required', 'boolean'],
            'overdue_repurchase.grace_days' => ['required', 'integer', 'min:0', 'max:60'],
            'overdue_repurchase.max_days_overdue' => ['required', 'integer', 'min:1', 'max:365'],
            'lagging_segments.enabled' => ['required', 'boolean'],
            'lagging_segments.segment_ids' => ['present', 'array', 'max:20'],
            'lagging_segments.segment_ids.*' => ['integer', Rule::exists('segments', 'id')->where('tenant_id', $tenantId)],
            'lagging_segments.days_without_purchase' => ['required', 'integer', 'min:1', 'max:730'],
            'upsell.enabled' => ['required', 'boolean'],
            'upsell.min_orders' => ['required', 'integer', 'min:1', 'max:100'],
            'upsell.max_churn_risk' => ['required', 'numeric', 'min:0', 'max:100'],
            'upsell.below_average_ratio' => ['required', 'numeric', 'min:0.1', 'max:1'],
            'default_channel' => ['required', Rule::in(InboxSettings::CHANNELS)],
            'default_assignee' => ['present', 'nullable', 'integer', $this->memberRule()],
        ]);
        $tenant->settings = [...($tenant->settings ?? []), 'commercial_inbox' => $data];
        $tenant->save();

        return response()->json(['data' => InboxSettings::of($tenant)]);
    }

    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }

    /** An advisor must belong to the current tenant. */
    private function memberRule(): Exists
    {
        return Rule::exists('tenant_user', 'user_id')->where('tenant_id', app(TenantContext::class)->id());
    }

    /** @return array<string, int> open tasks per queue */
    private function openCounts(): array
    {
        $counts = AccountActivity::query()->where('type', 'task')->whereNull('completed_at')->whereNotNull('queue')
            ->groupBy('queue')->selectRaw('queue, count(*) AS total')->pluck('total', 'queue');

        return collect(InboxSettings::QUEUES)->mapWithKeys(fn (string $queue) => [$queue => (int) ($counts[$queue] ?? 0)])->all();
    }
}
