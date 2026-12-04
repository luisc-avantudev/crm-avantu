<?php

namespace App\Domain\Repurchase\Support;

/**
 * What a reminder about a product does given the stock:
 * send it as is, offer a substitute instead, or postpone it.
 */
final readonly class StockDecision
{
    /** @param 'send'|'substitute'|'postpone' $action */
    public function __construct(
        public string $action,
        public int $productId,
        public ?string $reason = null,
        public ?float $quantity = null,
    ) {}

    public static function send(int $productId, ?float $quantity = null): self
    {
        return new self('send', $productId, null, $quantity);
    }
}
