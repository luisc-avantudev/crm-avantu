<?php

namespace App\Domain\Integrations\Support;

final readonly class ProductPrice
{
    public function __construct(
        public string $key,
        public float $price,
        public ?float $listPrice = null,
        public ?string $promotion = null,
        public ?string $currency = null,
    ) {}

    public function discounted(): bool
    {
        return $this->listPrice !== null && $this->price < $this->listPrice;
    }
}
