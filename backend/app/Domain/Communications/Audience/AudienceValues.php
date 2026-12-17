<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Accounts\Support\Pets;
use App\Domain\Forms\Actions\IssueFormLink;
use App\Domain\Forms\Models\DataForm;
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

    /**
     * Column with each recipient's personal link to the campaign's data form. Only
     * present when the campaign has a form; the link identifies the account.
     */
    public const LINK_COLUMN = 'enlace';

    public const LINK_LABEL = 'Enlace personal al formulario de la campaña';

    public function __construct(private readonly TenantContext $context, private readonly IssueFormLink $links) {}

    /** Columns that need the mascotas module. */
    public const PET_COLUMNS = ['mascota'];

    /** @return list<string> the columns of the tenant in context (plus the form link when there is a form) */
    public static function keys(bool $withLink = false): array
    {
        $pets = Pets::enabled();
        $keys = array_values(array_filter(array_keys(self::COLUMNS), fn (string $key): bool => $pets || ! in_array($key, self::PET_COLUMNS, true)));

        return $withLink ? [...$keys, self::LINK_COLUMN] : $keys;
    }

    /** @return list<array{key: string, label: string}> */
    public static function columns(bool $withLink = false): array
    {
        return array_map(fn (string $key): array => ['key' => $key, 'label' => self::COLUMNS[$key] ?? self::LINK_LABEL], self::keys($withLink));
    }

    /**
     * @param  list<array{account_id: int, account_name: string, contact_id: int, contact_name: string, address: string}>  $rows
     * @param  DataForm|null  $form  the campaign's data form: adds each account's personal link (made if needed)
     * @return list<array<string, string>> values for each row, in the same order
     */
    public function for(array $rows, ?DataForm $form = null, ?int $campaignId = null): array
    {
        if ($rows === []) {
            return [];
        }
        $accountIds = array_values(array_unique(array_column($rows, 'account_id')));
        $contactIds = array_values(array_unique(array_column($rows, 'contact_id')));

        $contacts = DB::table('contacts')->whereIn('id', $contactIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $lastOrders = DB::table('account_scores')->whereIn('account_id', $accountIds)->pluck('last_order_at', 'account_id');
        // Latest pet (any record with a name and a species) per account.
        $pets = ! Pets::enabled() ? collect() : DB::table('custom_records')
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

        $keys = self::keys($form !== null);
        $links = [];
        if ($form !== null) {
            $owners = [];
            foreach ($rows as $row) {
                $owners[$row['account_id']] ??= $row['contact_id'];
            }
            $links = $this->links->many($form, $owners, 'campaign', $campaignId);
        }

        return array_map(function (array $row) use ($contacts, $lastOrders, $pets, $cycles, $keys, $links): array {
            $contact = $contacts->get($row['contact_id']);
            $cycle = $cycles->get($row['account_id']);

            $values = [
                'nombre' => trim((string) ($contact->first_name ?? '')) ?: $row['account_name'],
                'apellido' => trim((string) ($contact->last_name ?? '')),
                'cuenta' => $row['account_name'],
                'mascota' => (string) ($pets->get($row['account_id']) ?? ''),
                'producto_habitual' => (string) ($cycle->name ?? ''),
                'proxima_recompra' => $this->date($cycle->next_estimated_at ?? null),
                'ultima_compra' => $this->date($lastOrders->get($row['account_id'])),
                self::LINK_COLUMN => $links[$row['account_id']] ?? '',
            ];

            return array_intersect_key($values, array_flip($keys));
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
