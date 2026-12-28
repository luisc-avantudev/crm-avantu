<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Audience\AudienceCsv;
use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Models\CampaignRecipient;
use App\Domain\Communications\Models\WhatsAppTemplateVariables;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The calls that keep a campaign in Bridge in step with the CRM: the draft, its
 * recipients file (inspect, validate, replace), the preview with costs, sending,
 * cancelling, resuming and reading its status back.
 */
final class BridgeCampaigns
{
    public function __construct(private readonly BridgeClient $client) {}

    /** @return array<string, mixed> the draft as Bridge expects it, complete (PATCH replaces the whole draft) */
    public function payload(Campaign $campaign): array
    {
        return array_filter([
            'channel' => $campaign->channel,
            'name' => $campaign->name,
            'phone_number_id' => $campaign->channel === 'whatsapp' ? $campaign->phone_number_id : null,
            'template_id' => $campaign->channel === 'whatsapp' ? $campaign->template_id : null,
            'smtp_profile_id' => $campaign->channel === 'email' && ! $campaign->viaMailrelay() ? $campaign->smtp_profile_id : null,
            'email_provider_profile_id' => $campaign->viaMailrelay() ? $campaign->email_provider_profile_id : null,
            'email_audience_id' => $campaign->viaMailrelay() ? $campaign->email_audience_id : null,
            'subject' => $campaign->channel === 'email' ? $campaign->subject : null,
            'text' => $campaign->channel === 'whatsapp' ? null : $campaign->text,
            'text_format' => $campaign->channel === 'email' ? ($campaign->text_format ?? 'plain') : null,
            'html' => $campaign->channel === 'email' && $campaign->text_format === 'html' ? $this->html($campaign) : null,
            // Each recipient's form link is personal: Bridge asks to keep such links out of click tracking.
            'tracking' => $campaign->channel === 'email' && $campaign->text_format === 'html' && $campaign->form_id !== null ? ['clicks' => false] : null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /** Mailrelay loads the images from the CRM; by SMTP they travel inside the email. */
    private function html(Campaign $campaign): ?string
    {
        return $campaign->viaMailrelay() && $campaign->html !== null
            ? HostedImages::publish(app(TenantContext::class)->getOrFail(), $campaign->html)
            : $campaign->html;
    }

    public function createDraft(Campaign $campaign): void
    {
        $item = $this->item($this->client->post('/campaigns', $this->payload($campaign)));
        $id = $item['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new BridgeError('Bridge no devolvió el id de la campaña.');
        }
        $campaign->forceFill(['bridge_campaign_id' => $id])->save();
        $this->apply($campaign, $item);
    }

    /** Sends the whole draft again. Bridge requires an empty recipient list to change content or line. */
    public function updateDraft(Campaign $campaign): void
    {
        $this->client->put($this->path($campaign, '/recipients'), ['items' => []]);
        $this->apply($campaign, $this->item($this->client->patch($this->path($campaign), $this->payload($campaign))));
    }

    /**
     * Uploads the recipients file: inspect to learn the campaign's columns, validate,
     * then replace the whole list. Returns how many Bridge imported.
     */
    public function uploadRecipients(Campaign $campaign, string $csv, string $filename): int
    {
        $path = $this->path($campaign, '/recipients/import');
        $inspection = $this->client->upload($path, ['mode' => 'inspect'], $csv, $filename);
        $mapping = $this->mapping($campaign, $inspection);
        $fields = ['mapping' => json_encode($mapping, JSON_THROW_ON_ERROR)];

        $validation = $this->client->upload($path, $this->fields([...$fields, 'mode' => 'validate', 'revision' => $this->revision($inspection)]), $csv, $filename);
        if ((int) ($validation['invalid'] ?? 0) > 0) {
            throw new BridgeError('Bridge encontró destinatarios inválidos en el archivo.', 422, ['rows' => $this->rows($validation)]);
        }
        $replace = $this->client->upload($path, $this->fields([...$fields, 'mode' => 'replace', 'revision' => $this->revision($validation)]), $csv, $filename);
        $campaign->forceFill(['bridge_revision' => $this->revision($replace) ?? $campaign->bridge_revision])->save();

        return (int) ($replace['imported'] ?? $replace['valid'] ?? 0);
    }

    /** @return array<string, mixed> recipients, segments, costs and whether it can be sent */
    public function preview(Campaign $campaign): array
    {
        $preview = $this->client->get($this->path($campaign, '/preview'));
        $campaign->forceFill(array_filter([
            'bridge_revision' => $this->revision($preview),
            'estimated_cost' => $this->decimal($preview['estimated'] ?? null),
            'charged_cost' => $this->decimal($preview['charged'] ?? null),
            'currency' => is_string($preview['currency'] ?? null) ? mb_substr($preview['currency'], 0, 3) : null,
        ], fn ($value) => $value !== null))->save();

        return [
            'recipients' => (int) ($preview['recipients'] ?? 0),
            'segments' => isset($preview['segments']) ? (int) $preview['segments'] : null,
            'estimated' => $this->decimal($preview['estimated'] ?? null),
            'currency' => $campaign->currency,
            'send_enabled' => (bool) ($preview['send_enabled'] ?? false),
            'sample' => is_array($preview['sample'] ?? null) ? $preview['sample'] : null,
            'sender' => is_array($preview['sender'] ?? null) ? $preview['sender'] : null,
            'tracking_revision' => is_numeric($preview['tracking_revision'] ?? null) ? (int) $preview['tracking_revision'] : null,
            'tracking_policy' => EmailTracking::policy($preview['tracking_policy'] ?? null) ?? $campaign->tracking_policy,
            'email_images' => self::images($preview['email_images'] ?? null),
            'email_audience' => self::emailAudience($preview['email_audience'] ?? null),
            'email_audience_error' => self::audienceError($preview['email_audience_error'] ?? null),
        ];
    }

    /**
     * How many recipients are active contacts of the Mailrelay group, and how many stay out.
     *
     * @return array{eligible: int, excluded: int}|null
     */
    private static function emailAudience(mixed $audience): ?array
    {
        return is_array($audience) && is_numeric($audience['eligible'] ?? null)
            ? ['eligible' => (int) $audience['eligible'], 'excluded' => is_numeric($audience['excluded'] ?? null) ? (int) $audience['excluded'] : 0]
            : null;
    }

    /** Why Bridge could not check the recipients against the Mailrelay group. */
    private static function audienceError(mixed $error): ?string
    {
        if (! is_array($error) || $error === []) {
            return null;
        }
        $message = $error['message'] ?? $error['code'] ?? null;

        return is_string($message) && $message !== '' ? mb_substr($message, 0, 500) : 'Bridge no pudo revisar el grupo de Mailrelay.';
    }

    /**
     * Bridge's cleanup of an HTML fragment for the editor: allowed markup and styles,
     * images moved to cid: references (returned apart) and how many were dropped.
     * Creates nothing in Bridge. With $hosted (Mailrelay) the HTTPS images stay as they are.
     *
     * @return array{html: string, images: list<array{cid: string, content_type: string, data: string}>, skipped_images: int}
     */
    public function normalizeHtml(string $html, bool $hosted = false): array
    {
        $json = $this->client->post('/campaigns/email-content/preview', $hosted ? ['html' => $html, 'hosted_images' => true] : ['html' => $html]);

        return [
            'html' => is_string($json['html'] ?? null) ? $json['html'] : '',
            'images' => self::images($json['images'] ?? null),
            'skipped_images' => (int) ($json['skipped_images'] ?? 0),
        ];
    }

    /** @return list<array{cid: string, content_type: string, data: string}> */
    private static function images(mixed $images): array
    {
        $result = [];
        foreach (is_array($images) ? array_slice($images, 0, 5) : [] as $image) {
            if (is_array($image) && is_string($image['cid'] ?? null) && is_string($image['data'] ?? null)
                && in_array($image['content_type'] ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                $result[] = ['cid' => $image['cid'], 'content_type' => (string) $image['content_type'], 'data' => $image['data']];
            }
        }

        return $result;
    }

    /** $trackingRevision is the one of the preview that was reviewed: Bridge refuses (409) if the tracking changed since. */
    public function send(Campaign $campaign, ?string $budget, ?int $trackingRevision = null): void
    {
        $this->client->post($this->path($campaign, '/send'), array_filter([
            'confirm' => true,
            'revision' => $campaign->bridge_revision,
            'budget' => $campaign->channel === 'sms' ? $budget : null,
            'tracking_revision' => $campaign->channel === 'email' ? $trackingRevision : null,
        ], fn ($value) => $value !== null));
        $this->refresh($campaign);
    }

    public function cancel(Campaign $campaign): void
    {
        $this->apply($campaign, $this->item($this->client->post($this->path($campaign, '/cancel'))));
    }

    public function resume(Campaign $campaign, ?string $budget): void
    {
        $this->client->post($this->path($campaign, '/resume'), array_filter([
            'confirm' => true, 'budget' => $budget, 'revision' => $campaign->bridge_revision,
        ], fn ($value) => $value !== null));
        $this->refresh($campaign);
    }

    /** Sends again the emails Bridge knows were refused. $retry is what the person confirmed: a 409 means it changed. */
    public function retry(Campaign $campaign, string $revision, int $count): void
    {
        $this->client->post($this->path($campaign, '/retry'), ['confirm' => true, 'revision' => $revision, 'count' => $count]);
        $this->refresh($campaign);
    }

    /** Reads the campaign from Bridge and updates the local copy. */
    public function refresh(Campaign $campaign): void
    {
        $this->apply($campaign, $this->item($this->client->get($this->path($campaign))));
    }

    /**
     * Reads every recipient's result from Bridge and writes it on the
     * local copy and the customers' timelines. Returns how many changed.
     */
    public function syncRecipients(Campaign $campaign, RecipientStatus $status = new RecipientStatus): int
    {
        $path = $this->path($campaign, '/recipients');
        $locals = $campaign->recipients()->where('is_holdout', false)->get();
        $byId = $locals->filter(fn (CampaignRecipient $recipient) => $recipient->bridge_recipient_id !== null)->keyBy('bridge_recipient_id');
        $byAddress = $locals->keyBy(fn (CampaignRecipient $recipient) => RecipientStatus::addressKey($recipient->address) ?? '');
        $changed = 0;
        $lastPage = (int) ceil(max($campaign->recipient_count, $locals->count()) / 200) + 1;
        for ($page = 1; $page <= $lastPage; $page++) {
            $json = $this->client->get($path, ['page' => $page, 'per_page' => 200, 'include_tracking' => $campaign->channel === 'email' ? 'true' : null]);
            foreach ((array) ($json['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $local = $byId->get(is_string($item['id'] ?? null) ? $item['id'] : '')
                    ?? $byAddress->get(RecipientStatus::addressKey($campaign->channel === 'email' ? ($item['email'] ?? null) : ($item['phone_number'] ?? null)) ?? '-');
                if ($local instanceof CampaignRecipient && $status->apply($campaign, $local, $item, force: true)) {
                    $changed++;
                }
            }
            if ($page >= (int) ($json['pages'] ?? 1)) {
                break;
            }
        }
        $campaign->forceFill(['recipients_synced_at' => now()])->save();

        return $changed;
    }

    /**
     * Reads the opens and clicks of an email campaign. They complement the results, so
     * a failure is logged and the last known totals stay.
     */
    public function syncTracking(Campaign $campaign): void
    {
        if ($campaign->channel !== 'email') {
            return;
        }
        try {
            $item = $this->item($this->client->get($this->path($campaign, '/tracking')));
            $campaign->forceFill([
                'tracking' => EmailTracking::totals($item),
                'tracking_policy' => EmailTracking::policy($item['policy'] ?? null) ?? $campaign->tracking_policy,
            ]);
        } catch (BridgeError $error) {
            Log::warning('Bridge campaign tracking failed', ['campaign_id' => $campaign->id, 'error' => $error->getMessage()]);
        }
        $campaign->forceFill(['tracking_checked_at' => now()])->save();
    }

    /** @param array<mixed> $item */
    public function apply(Campaign $campaign, array $item): void
    {
        self::applyItem($campaign, $item);
    }

    /**
     * Writes a Bridge campaign (or the data of a campaign.status event) on the local copy.
     *
     * @param  array<mixed>  $item
     */
    public static function applyItem(Campaign $campaign, array $item): void
    {
        $status = $item['status'] ?? null;
        $campaign->forceFill(array_filter([
            'status' => is_string($status) && in_array($status, Campaign::STATUSES, true) ? $status : null,
            'sent_count' => isset($item['sent_count']) ? (int) $item['sent_count'] : null,
            'failed_count' => isset($item['failed_count']) ? (int) $item['failed_count'] : null,
            'sms_budget' => is_numeric($item['sms_budget'] ?? null) ? (string) $item['sms_budget'] : null,
            'completed_at' => is_string($item['completed_at'] ?? null) ? Carbon::parse($item['completed_at']) : null,
            'tracking_policy' => EmailTracking::policy($item['tracking_policy'] ?? null),
        ], fn ($value) => $value !== null))->forceFill([
            'pause_reason' => is_string($item['pause_reason'] ?? null) ? mb_substr($item['pause_reason'], 0, 255) : null,
            // A webhook event may come without the delivery detail: what was known stays.
            'provider_error' => array_key_exists('provider_delivery', $item) ? self::providerError($item) : $campaign->provider_error,
            'email_retry' => array_key_exists('retry', $item) ? self::emailRetry($item['retry']) : $campaign->email_retry,
            'last_synced_at' => now(),
        ])->save();
    }

    /** @return array{revision: string, count: int}|null the emails that can be sent again without duplicates */
    private static function emailRetry(mixed $retry): ?array
    {
        $revision = is_array($retry) ? ($retry['revision'] ?? null) : null;
        $count = is_array($retry) && is_numeric($retry['count'] ?? null) ? (int) $retry['count'] : 0;

        return is_scalar($revision) && preg_match('/^[0-9]+$/', (string) $revision) === 1 && $count > 0 ? ['revision' => (string) $revision, 'count' => $count] : null;
    }

    /** @param array<mixed> $item */
    private static function providerError(array $item): ?string
    {
        $delivery = is_array($item['provider_delivery'] ?? null) ? $item['provider_delivery'] : [];

        return is_string($delivery['error'] ?? null) && $delivery['error'] !== '' ? mb_substr($delivery['error'], 0, 500) : null;
    }

    /**
     * Which file column goes to each campaign field: the address column, and each
     * `value:<name>` the message uses to the CRM column of the same name.
     *
     * @param  array<mixed>  $inspection
     * @return array<string, int>
     */
    private function mapping(Campaign $campaign, array $inspection): array
    {
        $headers = array_map(fn (mixed $header): string => mb_strtolower(trim((string) $header)), (array) ($inspection['headers'] ?? []));
        $index = array_flip($headers);
        $address = AudienceCsv::addressColumn($campaign->channel);
        $mapping = [];
        $missing = [];
        // A WhatsApp variable named otherwise ({{producto}}) uses the CRM variable saved for
        // the template in Plantillas, sent in that variable's column.
        $saved = $campaign->channel === 'whatsapp' ? WhatsAppTemplateVariables::of($campaign->template_id) : [];
        $formKey = $campaign->form_id === null ? null : DataForm::query()->whereKey($campaign->form_id)->value('key');
        foreach ((array) ($inspection['fields'] ?? []) as $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null)) {
                continue;
            }
            $key = $field['key'];
            $column = $key === $address ? $address : (str_starts_with($key, 'value:') ? mb_strtolower(substr($key, 6)) : $key);
            if (! isset($index[$column]) && isset($saved[$column])) {
                $column = AudienceValues::column($saved[$column], $formKey) ?? $column;
            }
            if ($column === AudienceValues::EMAIL_VARIABLE && ! isset($index[$column]) && $campaign->channel === 'email') {
                $column = $address;
            }
            if (isset($index[$column])) {
                $mapping[$key] = $index[$column];
            } elseif ((bool) ($field['required'] ?? false)) {
                $missing[] = str_starts_with($key, 'value:') ? substr($key, 6) : $key;
            }
        }
        if ($missing !== []) {
            throw new BridgeError(
                'El mensaje usa variables que el CRM no envía: '.implode(', ', $missing).'. Usa solo: '.implode(', ', array_slice($headers, 1)).'.',
                422,
            );
        }
        $mapping[$address] ??= 0;

        return $mapping;
    }

    /**
     * @param  array<mixed>  $validation
     * @return list<string>
     */
    private function rows(array $validation): array
    {
        $rows = [];
        foreach (array_slice((array) ($validation['errors'] ?? []), 0, 20) as $error) {
            if (is_array($error)) {
                $rows[] = 'Fila '.(is_scalar($error['row'] ?? null) ? $error['row'] : '?').': '.mb_substr((string) ($error['message'] ?? ''), 0, 200);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, string|null>  $fields
     * @return array<string, string>
     */
    private function fields(array $fields): array
    {
        return array_filter($fields, fn (?string $value): bool => $value !== null);
    }

    /** @param array<mixed> $json */
    private function revision(array $json): ?string
    {
        $revision = $json['revision'] ?? null;

        return is_scalar($revision) && preg_match('/^[0-9]{1,10}$/', (string) $revision) === 1 ? (string) $revision : null;
    }

    private function decimal(mixed $value): ?string
    {
        return is_numeric($value) ? (string) $value : null;
    }

    /**
     * @param  array<mixed>  $json
     * @return array<mixed>
     */
    private function item(array $json): array
    {
        return is_array($json['item'] ?? null) ? $json['item'] : $json;
    }

    private function path(Campaign $campaign, string $suffix = ''): string
    {
        if ($campaign->bridge_campaign_id === null) {
            throw new BridgeError('La campaña todavía no existe en Bridge.', 409);
        }

        return '/campaigns/'.$campaign->bridge_campaign_id.$suffix;
    }
}
