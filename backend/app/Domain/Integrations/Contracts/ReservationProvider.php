<?php

namespace App\Domain\Integrations\Contracts;

use Carbon\CarbonInterface;

/** Holds stock for a customer. Only connectors whose source system allows it implement this. */
interface ReservationProvider
{
    public function supportsReservations(): bool;

    /** @return string the reservation id in the source system */
    public function reserve(string $key, float $quantity, ?string $store, ?string $accountRef, ?CarbonInterface $until): string;
}
