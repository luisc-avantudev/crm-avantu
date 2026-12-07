<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Domain\Sales\Models\Lead;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Creates a lead from any channel (web form, public API, import, by hand).
 * With an external id the capture is idempotent per source: sending the same
 * lead again updates it instead of creating a second one, unless it was
 * already converted.
 */
final class CaptureLead
{
    public function __construct(private readonly WebhookPublisher $webhooks, private readonly TenantContext $context) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{lead: Lead, created: bool}
     */
    public function handle(string $source, array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(['source_detail', 'name', 'company', 'job_title', 'email', 'phone', 'document_type', 'document_number', 'estimated_value', 'notes', 'owner_id']));
        if (isset($attributes['email'])) {
            $attributes['email'] = mb_strtolower(trim((string) $attributes['email']));
        }
        if (isset($attributes['document_type'])) {
            $attributes['document_type'] = mb_strtolower((string) $attributes['document_type']);
        }
        $externalId = isset($data['external_id']) && $data['external_id'] !== '' ? (string) $data['external_id'] : null;

        [$lead, $created] = DB::transaction(function () use ($source, $externalId, $attributes): array {
            $existing = null;
            if ($externalId !== null) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['lead:'.$this->context->id().':'.$source.':'.$externalId]);
                $existing = Lead::query()->where('source', $source)->where('external_id', $externalId)->lockForUpdate()->first();
            }
            if ($existing !== null) {
                if ($existing->status !== 'converted') {
                    $existing->update($attributes);
                }

                return [$existing, false];
            }

            return [Lead::query()->create([...$attributes, 'source' => $source, 'external_id' => $externalId, 'status' => 'new']), true];
        });

        if ($created) {
            $this->webhooks->publish('lead.created', [
                'id' => $lead->id, 'source' => $lead->source, 'name' => $lead->name, 'company' => $lead->company, 'email' => $lead->email,
            ]);
        }

        return ['lead' => $lead, 'created' => $created];
    }
}
