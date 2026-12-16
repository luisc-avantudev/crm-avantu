<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The personal values sent with each recipient (CSV columns `value:<key>` in
 * Bridge), to fill the {{variables}} of the campaign's message.
 */
final class AudienceValues
{
    /** Column => label. */
    public const COLUMNS = [
        'nombre' => 'Nombre del contacto',
        'apellido' => 'Apellido del contacto',
        'cuenta' => 'Nombre de la cuenta',
        'mascota' => 'Nombre de la mascota',
        'producto_habitual' => 'Producto de la próxima recompra',
        'proxima_recompra' => 'Fecha de la próxima recompra',
        'ultima_compra' => 'Fecha de la última compra',
    ];

    public function __construct(private readonly TenantContext $context) {}

    /** @return list<array{key: string, label: string}> */
    public static function columns(): array
    {
        return array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys(self::COLUMNS), self::COLUMNS);
    }

    /**
     * @param  list<array{account_id: int, account_name: string, contact_id: int, contact_name: string, address: string}>  $rows
     * @return list<array<string, string>> values for each row, in the same order
     */
    public function for(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $accountIds = array_values(array_unique(array_column($rows, 'account_id')));
        $contactIds = array_values(array_unique(array_column($rows, 'contact_id')));

        $contacts = DB::table('contacts')->whereIn('id', $contactIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $lastOrders = DB::table('account_scores')->whereIn('account_id', $accountIds)->pluck('last_order_at', 'account_id');
        // Latest pet (any record with a name and a species) per account.
        $pets = DB::table('custom_records')
            ->whereIn('account_id', $accountIds)
            ->whereRaw("jsonb_exists(data, 'especie') AND NULLIF(data ->> 'nombre', '') IS NOT NULL")
            ->orderBy('account_id')->orderByDesc('updated_at')
            ->selectRaw("DISTINCT ON (account_id) account_id, data ->> 'nombre' AS name")
            ->pluck('name', 'account_id');
        // Next repurchase: the nearest upcoming date, else the latest overdue one.
        $cycles = DB::table('account_product_cycles')
            ->join('products', fn ($join) => $join->on('products.tenant_id', '=', 'account_product_cycles.tenant_id')->on('products.id', '=', 'account_product_cycles.product_id'))
            ->whereIn('account_product_cycles.account_id', $accountIds)
            ->whereNotNull('account_product_cycles.next_estimated_at')
            ->orderBy('account_product_cycles.account_id')
            ->orderByRaw('account_product_cycles.next_estimated_at < now()')
            ->orderByRaw('CASE WHEN account_product_cycles.next_estimated_at >= now() THEN account_product_cycles.next_estimated_at END ASC')
            ->orderByDesc('account_product_cycles.next_estimated_at')
            ->selectRaw('DISTINCT ON (account_product_cycles.account_id) account_product_cycles.account_id, products.name, account_product_cycles.next_estimated_at')
            ->get()->keyBy('account_id');

        return array_map(function (array $row) use ($contacts, $lastOrders, $pets, $cycles): array {
            $contact = $contacts->get($row['contact_id']);
            $cycle = $cycles->get($row['account_id']);

            return [
                'nombre' => trim((string) ($contact->first_name ?? '')) ?: $row['account_name'],
                'apellido' => trim((string) ($contact->last_name ?? '')),
                'cuenta' => $row['account_name'],
                'mascota' => (string) ($pets->get($row['account_id']) ?? ''),
                'producto_habitual' => (string) ($cycle->name ?? ''),
                'proxima_recompra' => $this->date($cycle->next_estimated_at ?? null),
                'ultima_compra' => $this->date($lastOrders->get($row['account_id'])),
            ];
        }, $rows);
    }

    private function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $tenant = $this->context->tenant();

        return Carbon::parse((string) $value)->setTimezone($tenant->timezone ?? 'UTC')
            ->settings(['locale' => str_replace('-', '_', $tenant->locale ?? 'es')])->isoFormat('LL');
    }
}
