<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Audience\AudienceCsv;
use App\Domain\Communications\Audience\AudienceFilters;
use App\Domain\Communications\Audience\AudienceResult;
use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Communications\Audience\BuildAudience;
use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates or edits a campaign draft: builds the audience, creates (or rewrites) the
 * draft in Bridge, uploads the recipients file, keeps the snapshot of who is in the
 * audience and asks Bridge for the preview with costs. Nothing is sent here.
 */
final class SaveCampaign
{
    /** Recipients Bridge imports per campaign by default. */
    public const BRIDGE_LIMIT = 1000;

    public function __construct(
        private readonly TenantContext $context,
        private readonly BuildAudience $audience,
        private readonly AudienceCsv $csv,
        private readonly AudienceValues $values,
    ) {}

    /**
     * @param  array<string, mixed>  $content  name and channel content (validated)
     * @param  array<string, mixed>  $audience  audience filters (validated)
     * @return array{campaign: Campaign, preview: array<string, mixed>}
     */
    public function handle(?Campaign $campaign, array $content, array $audience, ?int $userId): array
    {
        $bridge = $this->bridge();
        $isNew = $campaign === null;
        $campaign ??= new Campaign(['status' => 'draft', 'created_by' => $userId]);
        if (! $isNew && ! $campaign->editable()) {
            throw new BridgeError('Solo se puede editar una campaña que todavía no se ha enviado.', 409);
        }

        $campaign->fill([
            ...$content,
            'audience_filters' => $audience,
            'holdout_percent' => (int) ($audience['holdout_percent'] ?? 0),
        ]);
        $campaign->save();

        $filters = AudienceFilters::fromArray([...$audience, 'channel' => $campaign->channel, 'holdout_seed' => 'campaign:'.$campaign->id]);
        $result = $this->audience->handle($filters);
        $total = count($result->recipients);
        if ($total === 0 || $total > self::BRIDGE_LIMIT) {
            if ($isNew) {
                $campaign->delete();
            }
            throw ValidationException::withMessages(['audience' => $total === 0
                ? 'La población no tiene destinatarios con consentimiento y dato válido para este canal.'
                : 'Bridge acepta hasta '.number_format(self::BRIDGE_LIMIT, 0, ',', '.').' destinatarios por campaña y la población tiene '.number_format($total, 0, ',', '.').'. Ajusta los filtros o divide la campaña.']);
        }

        try {
            if ($campaign->bridge_campaign_id === null) {
                $bridge->createDraft($campaign);
            } else {
                $bridge->updateDraft($campaign);
            }
        } catch (Throwable $error) {
            if ($isNew && $campaign->bridge_campaign_id === null) {
                $campaign->delete();
            }
            throw $error;
        }

        $form = $campaign->form_id === null ? null : DataForm::query()->find($campaign->form_id);
        $contents = $this->csv->build($result, $form, $campaign->id);
        $filename = 'campana-'.$campaign->id.'.csv';
        $path = 'campaigns/'.$campaign->tenant_id.'/'.$filename;
        Storage::disk('local')->put($path, $contents);
        $this->snapshot($campaign, $result, $form);
        $campaign->forceFill([
            'csv_path' => $path,
            'recipient_count' => $total,
            'holdout_count' => count($result->holdout),
            'excluded_count' => $result->excludedTotal(),
        ])->save();

        $bridge->uploadRecipients($campaign, $contents, $filename);

        return ['campaign' => $campaign, 'preview' => $bridge->preview($campaign)];
    }

    public function bridge(): BridgeCampaigns
    {
        return new BridgeCampaigns(BridgeClient::forSettings(BridgeSettings::of($this->context->getOrFail())));
    }

    /** Who is in the audience now: recipients in file order, then the control group. */
    private function snapshot(Campaign $campaign, AudienceResult $result, ?DataForm $form): void
    {
        DB::transaction(function () use ($campaign, $result, $form): void {
            $campaign->recipients()->delete();
            $now = now();
            $rows = [];
            $values = $this->values->for($result->recipients, $form, $campaign->id);
            foreach ($result->recipients as $index => $recipient) {
                $rows[] = $this->row($campaign, $recipient, false, $index + 1, $values[$index] ?? [], $now);
            }
            foreach ($result->holdout as $recipient) {
                $rows[] = $this->row($campaign, $recipient, true, null, [], $now);
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('campaign_recipients')->insert($chunk);
            }
        });
    }

    /**
     * @param  array{account_id: int, contact_id: int, address: string}  $recipient
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private function row(Campaign $campaign, array $recipient, bool $holdout, ?int $rowNumber, array $values, mixed $now): array
    {
        return [
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'account_id' => $recipient['account_id'],
            'contact_id' => $recipient['contact_id'],
            'address' => $recipient['address'],
            'is_holdout' => $holdout,
            'row_number' => $rowNumber,
            'status' => $holdout ? 'holdout' : 'pending',
            'values' => json_encode((object) $values, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
