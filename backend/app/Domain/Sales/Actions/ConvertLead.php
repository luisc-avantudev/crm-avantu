<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Accounts\Actions\ResolveAccountIdentity;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Sales\Models\Lead;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a lead into an account, a contact and, optionally, an opportunity.
 *
 * Account: the one given, else the only account that matches the lead's
 * document, email or phone, else a new one (organization when the lead has a
 * company, person otherwise). Contact: an existing contact of the account
 * with the same email, else a new one. Everything happens in one transaction.
 */
final class ConvertLead
{
    public function __construct(
        private readonly ResolveAccountIdentity $identity,
        private readonly EnsureDefaultPipeline $pipelines,
        private readonly RecordSalesActivity $activity,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  array{account_id?: int|null, create_opportunity?: bool, opportunity_name?: string|null, amount?: float|int|string|null, expected_close_date?: string|null, pipeline_id?: int|null, owner_id?: int|null}  $options
     */
    public function handle(Lead $lead, array $options = []): Lead
    {
        if ($lead->status === 'converted') {
            throw ValidationException::withMessages(['lead' => 'Este lead ya fue convertido.']);
        }

        return DB::transaction(function () use ($lead, $options): Lead {
            $account = $this->account($lead, $options['account_id'] ?? null);
            $contact = $this->contact($lead, $account);

            $opportunity = null;
            if ($options['create_opportunity'] ?? true) {
                $pipeline = isset($options['pipeline_id']) ? SalesPipeline::query()->findOrFail((int) $options['pipeline_id']) : $this->pipelines->handle();
                $stage = $pipeline->firstOpenStage();
                if ($stage === null) {
                    throw ValidationException::withMessages(['pipeline_id' => 'El pipeline no tiene etapas abiertas.']);
                }
                $opportunity = Opportunity::query()->create([
                    'account_id' => $account->id,
                    'contact_id' => $contact->id,
                    'pipeline_id' => $pipeline->id,
                    'stage_id' => $stage->id,
                    'owner_id' => $options['owner_id'] ?? $lead->owner_id ?? auth()->id(),
                    'name' => ($options['opportunity_name'] ?? null) ?: ($lead->company ?: $lead->name),
                    'amount' => $options['amount'] ?? $lead->estimated_value ?? 0,
                    'currency' => $this->context->getOrFail()->currency,
                    'expected_close_date' => $options['expected_close_date'] ?? null,
                    'status' => 'open',
                    'stage_changed_at' => now(),
                    'source' => 'lead',
                    'lead_id' => $lead->id,
                ]);
            }

            $lead->update([
                'status' => 'converted',
                'account_id' => $account->id,
                'contact_id' => $contact->id,
                'opportunity_id' => $opportunity?->id,
                'converted_at' => now(),
            ]);
            $this->activity->handle($account->id, 'Lead convertido: '.$lead->name, $opportunity !== null ? 'Oportunidad creada: '.$opportunity->name : null);

            return $lead->refresh();
        });
    }

    private function account(Lead $lead, ?int $accountId): Account
    {
        if ($accountId !== null) {
            return Account::query()->findOrFail($accountId);
        }
        $match = $this->identity->handle($lead->document_number, $lead->email, $lead->phone, $lead->document_type);
        if ($match !== null) {
            return $match;
        }
        $organization = filled($lead->company);

        return Account::query()->create([
            'type' => $organization ? 'organization' : 'person',
            'name' => $organization ? $lead->company : $lead->name,
            'email' => $organization ? null : $lead->email,
            'phone' => $organization ? null : $lead->phone,
            'document_type' => $lead->document_type,
            'document_number' => $lead->document_number !== null ? mb_strtoupper(preg_replace('/[^[:alnum:]]/u', '', $lead->document_number) ?? '') : null,
        ]);
    }

    private function contact(Lead $lead, Account $account): Contact
    {
        if (filled($lead->email)) {
            $existing = $account->contacts()->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $lead->email)])->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        $parts = preg_split('/\s+/', trim($lead->name), 2) ?: [$lead->name];

        return $account->contacts()->create([
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? null,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'job_title' => $lead->job_title,
            'is_primary' => ! $account->contacts()->exists(),
        ]);
    }
}
