<?php

namespace App\Domain\Integrations\Contracts;

use App\Domain\Integrations\Support\Availability;

/** Stock in the source system (ERP/POS). README section 10. */
interface InventoryProvider
{
    /**
     * @param  list<string>  $keys  product keys as the source system knows them (SKU or external id)
     * @return array<string, Availability> by key; a key the source does not know is left out
     */
    public function availability(array $keys, ?string $store = null): array;
}
