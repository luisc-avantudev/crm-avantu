<?php

namespace App\Domain\Repurchase\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * How reminders deal with stock, how repurchase links are built and what
 * delivery conditions messages show (tenants.settings.repurchase).
 *
 * Stock check: when on, every reminder about a product asks the connector
 * for availability right before it is scheduled and again before it is sent.
 * Out of stock: offer an available substitute of the same substitute group
 * (if the tenant allows it), otherwise postpone it a few days; after
 * max_postpone_days it is suppressed. Unknown availability counts as out of stock.
 *
 * Cart link: cart_url with an {items} placeholder, each item written with
 * item_format ({key} and {quantity}) and joined with item_separator. For
 * example https://tienda.example.com/cart/add?items={items} with {key}:{quantity}.
 */
final readonly class RepurchaseSettings
{
    public const OUT_OF_STOCK_ACTIONS = ['substitute', 'postpone'];

    /** @param array<string, string> $deliveryByZone */
    public function __construct(
        public bool $stockCheck = false,
        public string $outOfStockAction = 'substitute',
        public int $postponeDays = 2,
        public int $maxPostponeDays = 14,
        public float $lowStockThreshold = 0,
        public int $demandHorizonDays = 14,
        public ?string $cartUrl = null,
        public string $itemFormat = '{key}:{quantity}',
        public string $itemSeparator = ',',
        public ?string $storeUrl = null,
        public int $linkDays = 30,
        public ?string $priceListKey = null,
        public ?string $deliveryConditions = null,
        public array $deliveryByZone = [],
    ) {}

    public static function of(Tenant $tenant): self
    {
        $stored = $tenant->settings['repurchase'] ?? [];

        return self::fromArray(is_array($stored) ? $stored : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $zones = is_array($data['delivery_by_zone'] ?? null) ? $data['delivery_by_zone'] : [];

        return new self(
            stockCheck: (bool) ($data['stock_check'] ?? false),
            outOfStockAction: in_array($data['out_of_stock_action'] ?? null, self::OUT_OF_STOCK_ACTIONS, true) ? $data['out_of_stock_action'] : 'substitute',
            postponeDays: max(1, min(30, (int) ($data['postpone_days'] ?? 2))),
            maxPostponeDays: max(1, min(60, (int) ($data['max_postpone_days'] ?? 14))),
            lowStockThreshold: max(0, (float) ($data['low_stock_threshold'] ?? 0)),
            demandHorizonDays: max(1, min(90, (int) ($data['demand_horizon_days'] ?? 14))),
            cartUrl: self::text($data['cart_url'] ?? null),
            itemFormat: self::text($data['item_format'] ?? null) ?? '{key}:{quantity}',
            itemSeparator: is_string($data['item_separator'] ?? null) && $data['item_separator'] !== '' ? $data['item_separator'] : ',',
            storeUrl: self::text($data['store_url'] ?? null),
            linkDays: max(1, min(365, (int) ($data['link_days'] ?? 30))),
            priceListKey: self::text($data['price_list_key'] ?? null),
            deliveryConditions: self::text($data['delivery_conditions'] ?? null),
            deliveryByZone: array_filter(array_map(fn ($value) => is_string($value) ? trim($value) : '', $zones), fn (string $value) => $value !== ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'stock_check' => $this->stockCheck,
            'out_of_stock_action' => $this->outOfStockAction,
            'postpone_days' => $this->postponeDays,
            'max_postpone_days' => $this->maxPostponeDays,
            'low_stock_threshold' => $this->lowStockThreshold,
            'demand_horizon_days' => $this->demandHorizonDays,
            'cart_url' => $this->cartUrl,
            'item_format' => $this->itemFormat,
            'item_separator' => $this->itemSeparator,
            'store_url' => $this->storeUrl,
            'link_days' => $this->linkDays,
            'price_list_key' => $this->priceListKey,
            'delivery_conditions' => $this->deliveryConditions,
            'delivery_by_zone' => (object) $this->deliveryByZone,
        ];
    }

    public function deliveryFor(?string $zone): string
    {
        if ($zone !== null) {
            foreach ($this->deliveryByZone as $name => $text) {
                if (mb_strtolower(trim((string) $name)) === mb_strtolower(trim($zone))) {
                    return $text;
                }
            }
        }

        return $this->deliveryConditions ?? '';
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
