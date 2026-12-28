<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Local copy of a Bridge campaign. Bridge owns its status and results; the CRM
 * keeps the content, the audience filters and who was in the audience.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string|null $bridge_campaign_id
 * @property string $channel whatsapp | email | sms
 * @property string $name
 * @property string $status draft | ready | scheduled | dispatching | sending | completed | failed | cancelled | paused
 * @property string|null $bridge_revision
 * @property string|null $phone_number_id
 * @property string|null $template_id
 * @property string|null $template_name
 * @property string|null $smtp_profile_id sender of an email sent by SMTP
 * @property string|null $email_provider_profile_id Mailrelay account, instead of the SMTP sender
 * @property int|null $email_audience_id Mailrelay group the email goes to
 * @property string|null $email_audience_name
 * @property string|null $provider_error what Mailrelay answered when it refused the email
 * @property string|null $subject
 * @property string|null $text
 * @property string|null $text_format plain | html (email)
 * @property string|null $html
 * @property array<string, mixed> $audience_filters
 * @property int $holdout_percent
 * @property int $recipient_count
 * @property int $holdout_count
 * @property int $excluded_count
 * @property int $sent_count
 * @property int $failed_count
 * @property string|null $estimated_cost
 * @property string|null $charged_cost
 * @property string|null $currency
 * @property string|null $sms_budget
 * @property string|null $pause_reason
 * @property string|null $csv_path
 * @property int|null $form_id data form whose personal links go in the {{enlace}} column
 * @property int|null $message_template_id CRM template (email or SMS) the text was copied from
 * @property array{opens: bool, clicks: bool, window_days: int, revision: int}|null $tracking_policy what Bridge measures in this email
 * @property array<string, int|string|null>|null $tracking opens and clicks totals (EmailTracking::totals)
 * @property array{revision: string, count: int}|null $email_retry refused emails Bridge can send again
 * @property Carbon|null $tracking_checked_at last time Bridge was asked for them
 * @property int|null $created_by
 * @property int|null $sent_by
 * @property Carbon|null $sent_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $recipients_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Campaign extends Model
{
    use BelongsToTenant;

    public const CHANNELS = ['whatsapp', 'email', 'sms'];

    public const STATUSES = ['draft', 'ready', 'scheduled', 'dispatching', 'sending', 'completed', 'failed', 'cancelled', 'paused'];

    /** Statuses Bridge still moves forward: the local copy must be refreshed. */
    public const ACTIVE = ['draft', 'ready', 'scheduled', 'dispatching', 'sending', 'paused'];

    /** Only a draft (or ready, not yet confirmed) campaign can be edited. */
    public const EDITABLE = ['draft', 'ready'];

    protected $fillable = [
        'bridge_campaign_id', 'channel', 'name', 'status', 'bridge_revision', 'phone_number_id', 'template_id', 'template_name',
        'smtp_profile_id', 'email_provider_profile_id', 'email_audience_id', 'email_audience_name', 'provider_error', 'subject', 'text', 'text_format', 'html', 'audience_filters', 'holdout_percent', 'recipient_count', 'holdout_count',
        'excluded_count', 'sent_count', 'failed_count', 'estimated_cost', 'charged_cost', 'currency', 'sms_budget', 'pause_reason',
        'csv_path', 'form_id', 'message_template_id', 'created_by', 'sent_by', 'sent_at', 'completed_at', 'last_synced_at', 'recipients_synced_at',
        'tracking_policy', 'tracking', 'tracking_checked_at', 'email_retry',
    ];

    protected function casts(): array
    {
        return [
            'audience_filters' => 'array',
            'tracking_policy' => 'array',
            'tracking' => 'array',
            'email_retry' => 'array',
            'tracking_checked_at' => 'datetime',
            'email_audience_id' => 'integer',
            'holdout_percent' => 'integer',
            'recipient_count' => 'integer',
            'holdout_count' => 'integer',
            'excluded_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'sent_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'recipients_synced_at' => 'datetime',
        ];
    }

    /** @return HasMany<CampaignRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /** An email that goes to a group of the company's Mailrelay account, not by SMTP. */
    public function viaMailrelay(): bool
    {
        return $this->channel === 'email' && $this->email_provider_profile_id !== null;
    }

    public function editable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }
}
