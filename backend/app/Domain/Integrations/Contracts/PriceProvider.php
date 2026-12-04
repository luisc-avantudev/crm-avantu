<?php

namespace App\Domain\Integrations\Contracts;

use App\Domain\Integrations\Support\ProductPrice;

/** Current prices and promotions in the source system. README section 10. */
interface PriceProvider
{
    /**
     * @param  list<string>  $keys
     * @return array<string, ProductPrice> by key
     */
    public function prices(array $keys, ?string $accountRef = null): array;
}
