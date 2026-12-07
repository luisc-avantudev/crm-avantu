<?php

namespace App\Domain\Sales\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * B2B sales settings (tenants.settings.sales).
 *
 * Repurchase opportunities: organization accounts whose estimated repurchase
 * date passed more than grace_days ago (and less than max_days_overdue) get an
 * opportunity in the default pipeline, worth what they usually buy of that
 * product. Quotes: numbering prefix, validity, default tax and terms.
 * Orders: an accepted quote becomes an order in the CRM, or is sent to the
 * ERP when order_destination is "erp" and the connector receives orders.
 * Lead form: public endpoint protected by a per-tenant token.
 */
final readonly class SalesSettings
{
    public const DESTINATIONS = ['crm', 'erp'];

    public function __construct(
        public bool $repurchaseOpportunities = true,
        public int $graceDays = 7,
        public int $maxDaysOverdue = 120,
        public int $closeInDays = 30,
        public string $quotePrefix = 'COT-',
        public int $quoteValidityDays = 30,
        public float $defaultTaxPercent = 0,
        public ?string $quoteTerms = null,
        public string $orderDestination = 'crm',
        public bool $leadFormEnabled = false,
        public ?string $leadFormToken = null,
    ) {}

    public static function of(Tenant $tenant): self
    {
        $stored = $tenant->settings['sales'] ?? [];

        return self::fromArray(is_array($stored) ? $stored : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $prefix = is_string($data['quote_prefix'] ?? null) ? preg_replace('/[^A-Za-z0-9\-_\/]/', '', $data['quote_prefix']) : null;

        return new self(
            repurchaseOpportunities: (bool) ($data['repurchase_opportunities'] ?? true),
            graceDays: max(0, min(90, (int) ($data['grace_days'] ?? 7))),
            maxDaysOverdue: max(1, min(730, (int) ($data['max_days_overdue'] ?? 120))),
            closeInDays: max(1, min(180, (int) ($data['close_in_days'] ?? 30))),
            quotePrefix: $prefix !== null && $prefix !== '' ? mb_substr($prefix, 0, 12) : 'COT-',
            quoteValidityDays: max(1, min(365, (int) ($data['quote_validity_days'] ?? 30))),
            defaultTaxPercent: max(0, min(100, (float) ($data['default_tax_percent'] ?? 0))),
            quoteTerms: is_string($data['quote_terms'] ?? null) && trim($data['quote_terms']) !== '' ? trim($data['quote_terms']) : null,
            orderDestination: in_array($data['order_destination'] ?? null, self::DESTINATIONS, true) ? $data['order_destination'] : 'crm',
            leadFormEnabled: (bool) ($data['lead_form_enabled'] ?? false),
            leadFormToken: is_string($data['lead_form_token'] ?? null) && $data['lead_form_token'] !== '' ? $data['lead_form_token'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'repurchase_opportunities' => $this->repurchaseOpportunities,
            'grace_days' => $this->graceDays,
            'max_days_overdue' => $this->maxDaysOverdue,
            'close_in_days' => $this->closeInDays,
            'quote_prefix' => $this->quotePrefix,
            'quote_validity_days' => $this->quoteValidityDays,
            'default_tax_percent' => $this->defaultTaxPercent,
            'quote_terms' => $this->quoteTerms,
            'order_destination' => $this->orderDestination,
            'lead_form_enabled' => $this->leadFormEnabled,
            'lead_form_token' => $this->leadFormToken,
        ];
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::fromArray([...$this->toArray(), ...$changes]);
    }

    public function save(Tenant $tenant): void
    {
        $tenant->settings = [...($tenant->settings ?? []), 'sales' => $this->toArray()];
        $tenant->save();
    }
}
