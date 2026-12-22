<?php

namespace App\Domain\Integrations\Esuite;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Which eSuite price list the CRM uses, and how to read a price from it.
 *
 * eSuite only fills `listas_precio` when the request names a list, and it has
 * no known endpoint to list them. So when the tenant did not configure one, the
 * ids are tried in order and the first that brings prices is used.
 */
final class EsuitePriceList
{
    /** Ids tried when no list is configured. */
    private const MAX_ID = 20;

    /** Products read per id: one without a price in the list does not rule the list out. */
    private const SAMPLE = 50;

    /** The configured list, or the first one with prices. Null when there is none: the normal price applies. */
    public static function resolve(EsuiteClient $client, EsuiteConfig $config): ?int
    {
        if ($config->priceListId !== null) {
            return $config->priceListId;
        }
        // Remembered for a day, also when there is none (0), so prices do not cost extra requests.
        $id = Cache::remember(
            'esuite:price-list:'.sha1($config->baseUrl.'|'.$config->username.'|'.$config->apiKey),
            now()->addDay(),
            fn (): int => self::discover($client, $config->delayMs),
        );

        return (int) $id > 0 ? (int) $id : null;
    }

    /**
     * The price of an item in that list. Null when the item has none (or it is zero).
     *
     * @param  array<mixed>  $item
     * @return array{price: float, before_tax: float|null}|null
     */
    public static function price(array $item, ?int $listId): ?array
    {
        if ($listId === null) {
            return null;
        }
        foreach ((array) ($item['listas_precio'] ?? []) as $entry) {
            if (! is_array($entry) || (int) ($entry['listaprecio_id'] ?? 0) !== $listId) {
                continue;
            }
            $price = $entry['valorventa_con_impuestos'] ?? null;
            if (is_numeric($price) && (float) $price > 0) {
                $beforeTax = $entry['valorventa'] ?? null;

                return ['price' => (float) $price, 'before_tax' => is_numeric($beforeTax) ? (float) $beforeTax : null];
            }
        }

        return null;
    }

    private static function discover(EsuiteClient $client, int $delayMs): int
    {
        for ($id = 1; $id <= self::MAX_ID; $id++) {
            if ($id > 1 && $delayMs > 0) {
                Sleep::for($delayMs)->milliseconds();
            }
            $json = $client->get('/items', ['listaprecio_id' => $id, 'page' => 1, 'per_page' => self::SAMPLE]) ?? [];
            foreach ((array) ($json['data'] ?? []) as $item) {
                if (is_array($item) && self::price($item, $id) !== null) {
                    return $id;
                }
            }
        }

        return 0;
    }
}
