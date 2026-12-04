<?php

namespace App\Domain\Integrations\Support;

final readonly class Availability
{
    public function __construct(
        public string $key,
        public float $quantity,
        public ?bool $available = null,
    ) {}

    /** In stock when the source says so, or else when the free quantity is above the threshold. */
    public function inStock(float $threshold = 0): bool
    {
        return $this->available ?? $this->quantity > $threshold;
    }
}
