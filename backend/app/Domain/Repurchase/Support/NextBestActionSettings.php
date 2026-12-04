<?php

namespace App\Domain\Repurchase\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The rules behind the Next Best Action (tenants.settings.next_best_action).
 * Each rule looks at one signal (a purchase cycle, a score or a cross-sell
 * suggestion), can be limited to a segment, and has a weight that orders the
 * actions it produces. The tenant tunes them without code.
 */
final class NextBestActionSettings
{
    /** Signals a rule can look at. */
    public const SIGNALS = ['cycle_overdue', 'cycle_upcoming', 'churn_risk', 'second_purchase', 'cross_sell', 'promo_sensitive'];

    public const CHANNELS = ['phone', 'whatsapp', 'email', 'sms'];

    /** @var list<array{key: string, label: string, signal: string, enabled: bool, weight: int, min_score: float|null, segment_id: int|null, channel: string}> */
    public const DEFAULTS = [
        ['key' => 'overdue_repurchase', 'label' => 'Llamar por recompra vencida', 'signal' => 'cycle_overdue', 'enabled' => true, 'weight' => 100, 'min_score' => null, 'segment_id' => null, 'channel' => 'phone'],
        ['key' => 'win_back', 'label' => 'Recuperar cliente en riesgo', 'signal' => 'churn_risk', 'enabled' => true, 'weight' => 90, 'min_score' => 70.0, 'segment_id' => null, 'channel' => 'phone'],
        ['key' => 'upcoming_replenishment', 'label' => 'Recordar la reposición', 'signal' => 'cycle_upcoming', 'enabled' => true, 'weight' => 80, 'min_score' => null, 'segment_id' => null, 'channel' => 'whatsapp'],
        ['key' => 'second_purchase', 'label' => 'Impulsar la segunda compra', 'signal' => 'second_purchase', 'enabled' => true, 'weight' => 60, 'min_score' => 50.0, 'segment_id' => null, 'channel' => 'whatsapp'],
        ['key' => 'cross_sell', 'label' => 'Ofrecer un producto complementario', 'signal' => 'cross_sell', 'enabled' => true, 'weight' => 50, 'min_score' => null, 'segment_id' => null, 'channel' => 'whatsapp'],
        ['key' => 'promotion', 'label' => 'Ofrecer una promoción', 'signal' => 'promo_sensitive', 'enabled' => true, 'weight' => 40, 'min_score' => 50.0, 'segment_id' => null, 'channel' => 'whatsapp'],
    ];

    /** Days before the estimated repurchase date in which a cycle counts as upcoming. */
    public const UPCOMING_DAYS = 7;

    /** @return list<array{key: string, label: string, signal: string, enabled: bool, weight: int, min_score: float|null, segment_id: int|null, channel: string}> */
    public static function rules(Tenant $tenant): array
    {
        $stored = $tenant->settings['next_best_action']['rules'] ?? null;

        return is_array($stored) && $stored !== [] ? array_values(array_map(self::normalize(...), $stored)) : self::DEFAULTS;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array{key: string, label: string, signal: string, enabled: bool, weight: int, min_score: float|null, segment_id: int|null, channel: string}
     */
    public static function normalize(array $rule): array
    {
        return [
            'key' => (string) ($rule['key'] ?? ''),
            'label' => (string) ($rule['label'] ?? ''),
            'signal' => in_array($rule['signal'] ?? null, self::SIGNALS, true) ? $rule['signal'] : 'cycle_upcoming',
            'enabled' => (bool) ($rule['enabled'] ?? true),
            'weight' => max(0, min(1000, (int) ($rule['weight'] ?? 50))),
            'min_score' => isset($rule['min_score']) && is_numeric($rule['min_score']) ? (float) $rule['min_score'] : null,
            'segment_id' => isset($rule['segment_id']) && is_numeric($rule['segment_id']) ? (int) $rule['segment_id'] : null,
            'channel' => in_array($rule['channel'] ?? null, self::CHANNELS, true) ? $rule['channel'] : 'whatsapp',
        ];
    }
}
