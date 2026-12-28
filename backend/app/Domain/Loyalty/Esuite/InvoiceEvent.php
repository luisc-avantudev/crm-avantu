<?php

namespace App\Domain\Loyalty\Esuite;

use Carbon\CarbonImmutable;

/** What the points need from an eSuite invoice, whatever shape the event comes in. */
final readonly class InvoiceEvent
{
    /** @param list<array{code: string, quantity: float, total: float}> $lines */
    public function __construct(
        public string $number,
        public ?string $document,
        public ?float $total,
        public ?CarbonImmutable $occurredAt,
        public bool $voided,
        public array $lines,
    ) {}
}
