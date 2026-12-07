<?php

namespace App\Domain\Integrations\Support;

final readonly class CreditTerms
{
    public function __construct(
        public ?float $limit = null,
        public ?float $available = null,
        public ?float $overdue = null,
        public ?int $termDays = null,
        public bool $blocked = false,
        public ?string $currency = null,
        public ?string $note = null,
    ) {}

    /** Whether an order of this amount fits in the available credit (true when the ERP gives no balance). */
    public function covers(float $amount): bool
    {
        return ! $this->blocked && ($this->available === null || $amount <= $this->available);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'limit' => $this->limit, 'available' => $this->available, 'overdue' => $this->overdue, 'term_days' => $this->termDays,
            'blocked' => $this->blocked, 'currency' => $this->currency, 'note' => $this->note,
        ];
    }
}
