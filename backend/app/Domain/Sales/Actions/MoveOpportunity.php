<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\SalesStage;
use Illuminate\Validation\ValidationException;

/**
 * Moves an opportunity to a stage of its pipeline (a drag on the board, or
 * "won"/"lost"). The status follows the stage kind; closing it records the
 * date, and losing it requires a reason.
 */
final class MoveOpportunity
{
    public function __construct(private readonly WebhookPublisher $webhooks, private readonly RecordSalesActivity $activity) {}

    public function handle(Opportunity $opportunity, SalesStage $stage, ?string $lostReason = null, ?int $position = null): Opportunity
    {
        if ($stage->pipeline_id !== $opportunity->pipeline_id) {
            throw ValidationException::withMessages(['stage_id' => 'La etapa no pertenece al pipeline de la oportunidad.']);
        }
        if ($stage->kind === SalesStage::LOST && blank($lostReason ?? $opportunity->lost_reason)) {
            throw ValidationException::withMessages(['lost_reason' => 'Indica el motivo de pérdida.']);
        }

        $previousStatus = $opportunity->status;
        $changedStage = $stage->id !== $opportunity->stage_id;
        $opportunity->fill([
            'stage_id' => $stage->id,
            'status' => $stage->kind,
            'lost_reason' => $stage->kind === SalesStage::LOST ? ($lostReason ?? $opportunity->lost_reason) : null,
            'closed_at' => $stage->kind === SalesStage::OPEN ? null : ($previousStatus === $stage->kind ? $opportunity->closed_at : now()),
        ]);
        if ($changedStage) {
            $opportunity->stage_changed_at = now()->toImmutable();
        }
        if ($position !== null) {
            $opportunity->position = $position;
        }
        $opportunity->save();

        if ($changedStage) {
            $this->activity->handle($opportunity->account_id, "Oportunidad «{$opportunity->name}» pasó a {$stage->name}", $stage->kind === SalesStage::LOST ? 'Motivo: '.$opportunity->lost_reason : null);
        }
        if ($stage->kind !== SalesStage::OPEN && $previousStatus !== $stage->kind) {
            $this->webhooks->publish('opportunity.'.$stage->kind, [
                'id' => $opportunity->id, 'account_id' => $opportunity->account_id, 'name' => $opportunity->name,
                'amount' => (float) $opportunity->amount, 'currency' => $opportunity->currency, 'lost_reason' => $opportunity->lost_reason,
            ]);
        }

        return $opportunity;
    }
}
