<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Communications\Bridge\EmailOptOuts;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Models\CampaignRecipient;
use Illuminate\Support\Carbon;

/**
 * Writes what Bridge reports about one recipient on the local copy, and keeps the
 * customer's timeline in step: one activity per campaign and recipient
 * (source_key campaign:{id}:{recipient}) that shows the latest status.
 *
 * Bridge does not document its recipient statuses, so unknown ones are kept as
 * they come and shown as they are.
 */
final class RecipientStatus
{
    /** Spanish names of the statuses Bridge and its providers are known to use. */
    public const LABELS = [
        'pending' => 'Pendiente',
        'queued' => 'En cola',
        'scheduled' => 'En cola',
        'reserved' => 'En cola',
        'sending' => 'Enviando',
        'sent' => 'Enviado',
        'accepted' => 'Enviado',
        'delivered' => 'Entregado',
        'read' => 'Leído',
        'opened' => 'Abierto',
        'clicked' => 'Clic en enlace',
        'replied' => 'Respondió',
        'failed' => 'Falló',
        'undelivered' => 'No entregado',
        'bounced' => 'Rebotado',
        'rejected' => 'Rechazado',
        'skipped' => 'Omitido',
        'cancelled' => 'Cancelado',
        'holdout' => 'Grupo de control',
    ];

    /** Webhook events may arrive out of order: a later status never goes back to an earlier one. */
    private const RANK = [
        'pending' => 0, 'queued' => 1, 'scheduled' => 1, 'reserved' => 1, 'sending' => 2, 'sent' => 3, 'accepted' => 3,
        'failed' => 3, 'undelivered' => 4, 'bounced' => 4, 'rejected' => 4, 'skipped' => 3, 'cancelled' => 3,
        'delivered' => 4, 'read' => 5, 'opened' => 5, 'clicked' => 6, 'replied' => 6,
    ];

    /** Statuses that mean the message did not reach the person. */
    public const FAILED = ['failed', 'undelivered', 'bounced', 'rejected'];

    /** Statuses that mean the message reached the person. */
    public const DELIVERED = ['delivered', 'read', 'opened', 'clicked', 'replied'];

    /** Statuses that mean the person read or opened the message (WhatsApp read receipt, email open). */
    public const READ = ['read', 'opened', 'clicked', 'replied'];

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }

    /**
     * The key used to match a Bridge recipient with the local one: the phone's
     * digits or the lowercase email.
     */
    public static function addressKey(?string $address): ?string
    {
        if ($address === null || trim($address) === '') {
            return null;
        }
        if (str_contains($address, '@')) {
            return mb_strtolower(trim($address));
        }
        $digits = preg_replace('/\D+/', '', $address) ?? '';

        return $digits === '' ? null : $digits;
    }

    /**
     * Applies one Bridge recipient (from the recipients list or from a webhook
     * event). The list is the source of truth and always wins ($force); a webhook
     * event is applied only when it moves the status forward.
     *
     * @param  array<mixed>  $item
     */
    public function apply(Campaign $campaign, CampaignRecipient $recipient, array $item, bool $force): bool
    {
        $status = is_string($item['status'] ?? null) && $item['status'] !== '' ? mb_strtolower(mb_substr($item['status'], 0, 30)) : null;
        // Bridge may keep its own status (delivered) and put the provider's later one (read) in provider_status.
        $provider = is_string($item['provider_status'] ?? null) ? mb_strtolower(trim($item['provider_status'])) : null;
        if ($status !== null && $provider !== null && in_array($provider, self::READ, true) && in_array($status, self::DELIVERED, true)
            && self::RANK[$provider] > self::RANK[$status]) {
            $status = $provider;
        }
        if ($status !== null && ! $force && (self::RANK[$status] ?? 0) < (self::RANK[$recipient->status] ?? 0)) {
            $status = null;
        }
        $changes = array_filter([
            'bridge_recipient_id' => is_string($item['id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $item['id']) === 1 ? $item['id'] : null,
            'status' => $status,
            'provider_status' => is_string($item['provider_status'] ?? null) ? mb_substr($item['provider_status'], 0, 60) : null,
            'error' => is_string($item['error'] ?? null) && $item['error'] !== '' ? mb_substr($item['error'], 0, 500) : null,
            'charged_cost' => is_numeric($item['charged_cost'] ?? null) ? (string) $item['charged_cost'] : null,
        ], fn ($value) => $value !== null);
        $statusChanged = isset($changes['status']) && $changes['status'] !== $recipient->status;
        if ($statusChanged) {
            $changes['status_at'] = $this->time($item['updated_at'] ?? $item['occurred_at'] ?? null);
            // First time it reached the person and first time it was read or opened: the metrics' timeline.
            if (in_array($changes['status'], self::DELIVERED, true) && $recipient->delivered_at === null) {
                $changes['delivered_at'] = $changes['status_at'];
            }
            if (in_array($changes['status'], self::READ, true) && $recipient->read_at === null) {
                $changes['read_at'] = $changes['status_at'];
            }
        }
        // Opens and clicks come apart from the status, which stays at "delivered" or "sent".
        $tracking = is_array($item['tracking'] ?? null) ? $item['tracking'] : [];
        foreach (['opens', 'clicks'] as $counter) {
            if (is_numeric($tracking[$counter] ?? null)) {
                $changes[$counter] = (int) $tracking[$counter];
            }
        }
        if ($recipient->read_at === null && is_string($tracking['first_open_at'] ?? null)) {
            $changes['read_at'] = $this->time($tracking['first_open_at'])->utc();
        }
        // Only the first time: the person may consent again later.
        $unsubscribed = ($tracking['unsubscribed'] ?? null) === true && $recipient->unsubscribed_at === null;
        if ($unsubscribed) {
            $changes['unsubscribed_at'] = $this->time($tracking['unsubscribed_at'] ?? null)->utc();
        }
        $recipient->fill($changes);
        if (! $recipient->isDirty()) {
            return false;
        }
        $recipient->save();
        if ($unsubscribed) {
            EmailOptOuts::withdraw($recipient->address, $recipient->contact_id, EmailOptOuts::UNSUBSCRIBED, $recipient->unsubscribed_at);
        }
        if ($statusChanged) {
            $this->timeline($campaign, $recipient);
        }

        return true;
    }

    /** The activity on the customer's timeline, created on the first status and updated afterwards. */
    private function timeline(Campaign $campaign, CampaignRecipient $recipient): void
    {
        if ($recipient->account_id === null || $recipient->is_holdout || in_array($recipient->status, ['pending', 'queued', 'scheduled', 'reserved'], true)) {
            return;
        }
        $channel = ['whatsapp' => 'WhatsApp', 'email' => 'Correo', 'sms' => 'SMS'][$campaign->channel] ?? $campaign->channel;
        $description = 'Estado: '.self::label($recipient->status)
            .($recipient->error !== null && in_array($recipient->status, self::FAILED, true) ? ' ('.$recipient->error.')' : '')
            .'. Enviado a '.$recipient->address.'.';

        AccountActivity::query()->updateOrCreate(
            ['source_key' => 'campaign:'.$campaign->id.':'.$recipient->id],
            [
                'account_id' => $recipient->account_id,
                'channel' => $campaign->channel,
                'type' => 'campaign',
                'title' => mb_substr("Campaña {$channel}: {$campaign->name}", 0, 255),
                'description' => $description,
                'occurred_at' => $campaign->sent_at ?? $recipient->status_at ?? now(),
            ],
        );
    }

    private function time(mixed $value): Carbon
    {
        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
            }
        }

        return now();
    }
}
