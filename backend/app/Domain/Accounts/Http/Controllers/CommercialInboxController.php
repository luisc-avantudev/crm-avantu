<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\AccountActivityResource;
use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;

class CommercialInboxController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $filters = $request->validate([
            'assigned_to' => ['sometimes', 'integer', 'min:1'], 'channel' => ['sometimes', Rule::in(['phone', 'email', 'sms', 'whatsapp'])],
            'product_id' => ['sometimes', 'integer', 'min:1'], 'segment_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['open', 'overdue', 'completed', 'all'])],
        ]);
        $query = AccountActivity::query()->where('type', 'task')->with(['account:id,name', 'actor:id,name', 'assignee:id,name', 'product:id,name', 'segment:id,name'])
            ->leftJoin('account_scores as scores', function ($join) {
                $join->on('scores.account_id', '=', 'account_activities.account_id')->on('scores.tenant_id', '=', 'account_activities.tenant_id');
            })
            ->select('account_activities.*')->selectRaw('COALESCE(scores.priority, 0) as account_priority');
        if (isset($filters['assigned_to'])) {
            $query->where('assigned_to', $filters['assigned_to']);
        }
        if (isset($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }
        if (isset($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }
        if (isset($filters['segment_id'])) {
            $query->where('segment_id', $filters['segment_id']);
        }
        match ($filters['status'] ?? 'open') {
            'open' => $query->whereNull('completed_at'),
            'overdue' => $query->whereNull('completed_at')->where('due_at', '<', now()),
            'completed' => $query->whereNotNull('completed_at'),
            default => null,
        };

        return AccountActivityResource::collection($query->orderByRaw('COALESCE(scores.priority, 0) DESC')->orderBy('due_at')->paginate(min(100, max(1, (int) $request->integer('per_page', 50)))));
    }

    public function outcome(Request $request, int $activity)
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['contacted', 'no_answer', 'purchase', 'follow_up', 'not_interested'])],
            'outcome_note' => ['sometimes', 'nullable', 'string', 'max:5000'], 'follow_up_at' => ['required_if:outcome,follow_up', 'nullable', 'date', 'after:now'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'channel' => ['sometimes', 'nullable', Rule::in(['phone', 'email', 'sms', 'whatsapp'])],
        ]);
        $record = DB::transaction(function () use ($activity, $data, $request) {
            $record = AccountActivity::query()->where('type', 'task')->lockForUpdate()->findOrFail($activity);
            if ($record->completed_at !== null) {
                abort(409, 'Esta tarea ya fue completada.');
            }
            if (isset($data['assigned_to']) && $data['assigned_to'] !== null && ! DB::table('tenant_user')->where('tenant_id', $record->tenant_id)->where('user_id', $data['assigned_to'])->exists()) {
                abort(422, 'El asesor no pertenece a este tenant.');
            }
            $record->update(['outcome' => $data['outcome'], 'outcome_note' => $data['outcome_note'] ?? null, 'completed_at' => now(), 'assigned_to' => $data['assigned_to'] ?? $record->assigned_to, 'channel' => $data['channel'] ?? $record->channel]);
            if ($data['outcome'] === 'follow_up') {
                AccountActivity::query()->create([
                    'account_id' => $record->account_id, 'actor_id' => $request->user()->getKey(), 'assigned_to' => $data['assigned_to'] ?? $record->assigned_to,
                    'product_id' => $record->product_id, 'segment_id' => $record->segment_id, 'channel' => $record->channel, 'type' => 'task',
                    'title' => 'Seguimiento: '.$record->title, 'description' => $data['outcome_note'] ?? $record->description, 'occurred_at' => now(), 'due_at' => $data['follow_up_at'],
                ]);
            }
            if ($data['outcome'] === 'purchase') {
                $pending = AccountActivity::query()->where('account_id', $record->account_id)->where('type', 'task')->whereNull('completed_at')->where('source_key', 'like', 'replenishment-cycle:%');
                if ($record->product_id !== null) {
                    $pending->where('product_id', $record->product_id);
                }
                $pending->update(['completed_at' => now(), 'outcome' => 'purchase', 'outcome_note' => 'Compra registrada durante el contacto.', 'updated_at' => now()]);
            }

            return $record;
        });

        return new AccountActivityResource($record->fresh()->load(['account:id,name', 'actor:id,name', 'assignee:id,name', 'product:id,name', 'segment:id,name']));
    }
}
