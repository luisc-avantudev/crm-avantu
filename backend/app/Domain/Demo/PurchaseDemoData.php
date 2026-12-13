<?php

namespace App\Domain\Demo;

use Carbon\CarbonImmutable;
use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Fictitious purchase history of a pet store, shaped exactly like eSuite's
 * API answers (/items, /providers, /invoices/?id=N), so the demo goes through
 * the same sync code as the real ERP (SyncFromEsuite → EsuiteMapper →
 * SyncProducts / IngestOrders). Nothing here is real data.
 *
 * Deterministic: the same seed, customer count and day give the same data.
 * Dates are relative to "today", so the history always ends yesterday.
 *
 * Customer profiles (so every screen has something to show):
 *   loyal      buys the pet's food at a steady rhythm (cycle × 1.0–1.25)
 *   regular    a slower rhythm (cycle × 1.15–1.6)
 *   at_risk    regular, but the next purchase is already 3–8 weeks late
 *   churned    bought 2–6 times and stopped 3–8 months ago
 *   new        first purchase in the last 3 months
 *   one_time   a single purchase
 *   occasional only snacks, hygiene and accessories, now and then
 *
 * Each purchase comes after the customer's rhythm × 0.85–1.6 (people tend
 * to come back late). Reminder effect (control groups): from
 * REMINDERS_MONTHS ago, every food cycle gets a reminder 3 days before and on
 * the estimated date (last purchase + rhythm). A customer
 * in the treatment group comes back within the window more often than one in
 * the control group, so the incremental report shows a positive lift.
 *
 * @phpstan-type Item array{code: string, name: string, category: string, brand: string, species: string, price: int, recurrence: string, cycle: int|null, reminder: int|null, group: string|null}
 * @phpstan-type Pet array{nombre: string, especie: string, raza: string, tamano: string, fecha_nacimiento: string, etapa_vida: string}
 * @phpstan-type Customer array{document: string, name: string, first_name: string, last_name: string, email: string, phone: string, city: string, profile: string, species: string, pets: list<Pet>, consent: bool, delivery: bool, buys: bool}
 * @phpstan-type Reminder array{journey: string, document: string, product: string, anchor: string, scheduled: string, status: string}
 */
final class PurchaseDemoData
{
    public const DEFAULT_SEED = 2026;

    public const MONTHS = 12;

    /** Reminders "went live" this many months ago: older cycles have none. */
    public const REMINDERS_MONTHS = 6;

    /** Document eSuite uses for anonymous sales ("consumidor final"). */
    public const FINAL_CONSUMER = '222222222222';

    public const INVOICE_PREFIX = 'DEMO';

    private Randomizer $random;

    private CarbonImmutable $today;

    /** @var list<Customer>|null */
    private ?array $customers = null;

    /**
     * @param  CarbonImmutable  $today  midnight of today, in the tenant's time zone
     */
    public function __construct(private readonly int $seed, private readonly int $customerCount, CarbonImmutable $today)
    {
        $this->today = $today->startOfDay();
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /**
     * The catalog, with what the store team would configure in the CRM
     * (recurrence, cycle, reminder days, substitute group).
     *
     * @return list<Item>
     */
    public static function catalog(): array
    {
        $rows = [
            // code, name, category, brand, species, price (COP with tax), recurrence, cycle days, reminder days, substitute group
            ['DM-ALP-001', 'NUTRICAN ADULTO RAZA PEQUEÑA X 3 KG', 'Alimento', 'Nutrican', 'PERRO', 78900, 'consumption', 30, 5, 'perro-adulto-pequeno'],
            ['DM-ALP-002', 'NUTRICAN ADULTO RAZA MEDIANA X 8 KG', 'Alimento', 'Nutrican', 'PERRO', 168500, 'consumption', 35, 5, 'perro-adulto-mediano'],
            ['DM-ALP-003', 'NUTRICAN ADULTO RAZA GRANDE X 15 KG', 'Alimento', 'Nutrican', 'PERRO', 259900, 'consumption', 40, 5, 'perro-adulto-grande'],
            ['DM-ALP-004', 'DOGMAX ADULTO RAZA MEDIANA X 8 KG', 'Alimento', 'DogMax', 'PERRO', 149900, 'consumption', 35, 5, 'perro-adulto-mediano'],
            ['DM-ALP-005', 'DOGMAX CACHORRO X 4 KG', 'Alimento', 'DogMax', 'PERRO', 98500, 'consumption', 25, 5, 'perro-cachorro'],
            ['DM-ALP-006', 'NUTRICAN SENIOR X 8 KG', 'Alimento', 'Nutrican', 'PERRO', 172000, 'consumption', 38, 5, 'perro-senior'],
            ['DM-ALG-001', 'FELINOVA ADULTO X 1.5 KG', 'Alimento', 'Felinova', 'GATO', 62500, 'consumption', 25, 4, 'gato-adulto'],
            ['DM-ALG-002', 'MIAU SELECT ADULTO X 3 KG', 'Alimento', 'Miau Select', 'GATO', 89900, 'consumption', 35, 5, 'gato-adulto'],
            ['DM-ALG-003', 'FELINOVA ADULTO X 7 KG', 'Alimento', 'Felinova', 'GATO', 214000, 'consumption', 60, 6, 'gato-adulto'],
            ['DM-ALG-004', 'MIAU SELECT GATITO X 1.5 KG', 'Alimento', 'Miau Select', 'GATO', 58900, 'consumption', 25, 4, 'gato-gatito'],
            ['DM-ALG-005', 'FELINOVA CONTROL DE PESO X 3 KG', 'Alimento', 'Felinova', 'GATO', 97500, 'consumption', 35, 5, 'gato-control-peso'],
            ['DM-ARE-001', 'ARENA BIGOTES AGLOMERANTE X 10 KG', 'Arena', 'Bigotes', 'GATO', 45900, 'consumption', 21, 3, 'arena-gato'],
            ['DM-ARE-002', 'ARENA BIGOTES SILICA X 3.8 L', 'Arena', 'Bigotes', 'GATO', 38500, 'consumption', 21, 3, 'arena-gato'],
            ['DM-ANT-001', 'PIPETA ANTIPULGAS PERRO 10 A 20 KG', 'Antiparasitarios', 'Vetguard', 'PERRO', 54900, 'periodic_administration', 30, 5, 'antipulgas-perro'],
            ['DM-ANT-002', 'PIPETA ANTIPULGAS GATO', 'Antiparasitarios', 'Vetguard', 'GATO', 47900, 'periodic_administration', 30, 5, 'antipulgas-gato'],
            ['DM-ANT-003', 'DESPARASITANTE TABLETA PERRO', 'Antiparasitarios', 'Vetguard', 'PERRO', 28900, 'periodic_administration', 90, 7, null],
            ['DM-HIG-001', 'BOLSAS PARA EXCREMENTOS X 120 UND', 'Higiene', 'Pura Vida Pets', 'PERRO', 15900, 'replenishment', 45, 5, null],
            ['DM-HIG-002', 'SHAMPOO AVENA MASCOTAS X 500 ML', 'Higiene', 'Pura Vida Pets', '', 32900, 'occasional', null, null, null],
            ['DM-HIG-003', 'PAÑITOS HUMEDOS MASCOTAS X 100 UND', 'Higiene', 'Pura Vida Pets', '', 16500, 'occasional', null, null, null],
            ['DM-SNK-001', 'SNACK DENTAL PERRO X 200 GR', 'Snacks', 'DogMax', 'PERRO', 18900, 'occasional', null, null, null],
            ['DM-SNK-002', 'GALLETAS PREMIO PERRO X 500 GR', 'Snacks', 'Nutrican', 'PERRO', 22500, 'occasional', null, null, null],
            ['DM-SNK-003', 'SNACK CREMOSO GATO X 4 UND', 'Snacks', 'Miau Select', 'GATO', 14900, 'occasional', null, null, null],
            ['DM-ACC-001', 'COMEDERO ACERO INOXIDABLE', 'Accesorios', 'Pura Vida Pets', '', 29900, 'occasional', null, null, null],
            ['DM-ACC-002', 'CAMA ACOLCHADA MEDIANA', 'Accesorios', 'Pura Vida Pets', '', 119000, 'occasional', null, null, null],
            ['DM-ACC-003', 'RASCADOR PARA GATO', 'Accesorios', 'Bigotes', 'GATO', 89000, 'occasional', null, null, null],
            ['DM-ACC-004', 'JUGUETE MORDEDOR CAUCHO', 'Accesorios', 'DogMax', 'PERRO', 24900, 'occasional', null, null, null],
            ['DM-ACC-005', 'COLLAR AJUSTABLE CON PLACA', 'Accesorios', 'Pura Vida Pets', 'PERRO', 35000, 'occasional', null, null, null],
        ];

        return array_values(array_map(fn (array $row) => array_combine(
            ['code', 'name', 'category', 'brand', 'species', 'price', 'recurrence', 'cycle', 'reminder', 'group'],
            $row,
        ), $rows));
    }

    /**
     * Products sold out in the demo, so the stock check has something to show:
     * two with substitutes of the same group available (the reminder offers the
     * substitute) and two without (the reminder is postponed).
     */
    public const OUT_OF_STOCK = ['DM-ALG-001', 'DM-ARE-001', 'DM-ALP-001', 'DM-ANT-001'];

    /**
     * Stock per product (what eSuite would report), the same for the same seed.
     * It does not use the random sequence, so the history stays the same.
     *
     * @return list<array{external_id: string, quantity: int}>
     */
    public function stock(): array
    {
        return array_map(fn (array $item) => [
            'external_id' => $item['code'],
            'quantity' => in_array($item['code'], self::OUT_OF_STOCK, true) ? 0 : 6 + crc32($item['code'].$this->seed) % 75,
        ], self::catalog());
    }

    /**
     * GET /api/v1/items rows.
     *
     * @return list<array<string, mixed>>
     */
    public function items(): array
    {
        return array_map(fn (array $item) => [
            'codigointerno' => $item['code'],
            'codigo_barras' => '7700'.str_pad((string) (crc32($item['code']) % 100_000_000), 8, '0', STR_PAD_LEFT),
            'nombre' => $item['name'],
            'categoria' => $item['category'],
            'categoria_ruta' => [$item['category'] === 'Alimento' ? 'ALIMENTOS' : 'CUIDADO Y ACCESORIOS', mb_strtoupper($item['category'])],
            'marca' => $item['brand'],
            'etiquetas' => $item['species'] === '' ? [] : [['nombre' => $item['species'], 'tipo' => 'ESPECIE']],
            'precio_venta' => round($item['price'] / 1.19, 2),
            'precio_venta_con_impuestos' => $item['price'],
            'tasa_impuesto_total' => 19,
        ], self::catalog());
    }

    /**
     * The fictitious customers, with their pets and profile.
     *
     * @return list<Customer>
     */
    public function customers(): array
    {
        if ($this->customers !== null) {
            return $this->customers;
        }
        $profiles = ['loyal' => 30, 'regular' => 20, 'at_risk' => 10, 'churned' => 13, 'new' => 10, 'one_time' => 9, 'occasional' => 4, 'prospect' => 4];
        $customers = [];
        for ($i = 1; $i <= $this->customerCount; $i++) {
            $first = $this->pick(self::FIRST_NAMES);
            $last = $this->pick(self::LAST_NAMES).' '.$this->pick(self::LAST_NAMES);
            $species = $this->weighted(['Perro' => 50, 'Gato' => 35, 'Perro y gato' => 15]);
            $pets = $this->pets($species);
            $slug = $this->slug($first.'.'.explode(' ', $last)[0]);
            $profile = $this->weighted($profiles);
            $customers[] = [
                // Fictitious documents in a range no real cédula uses in this data set.
                'document' => (string) (9_900_000_000 + $i),
                'name' => mb_strtoupper($first.' '.$last),
                'first_name' => $first,
                'last_name' => $last,
                'email' => "{$slug}.{$i}@example.com",
                'phone' => '3009'.str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'city' => $this->weighted(['Bogotá' => 55, 'Chía' => 12, 'Cajicá' => 8, 'Medellín' => 10, 'Cali' => 8, 'Barranquilla' => 7]),
                'profile' => $profile,
                'species' => $species,
                'pets' => $pets,
                'consent' => $this->chance(0.85),
                'delivery' => $this->chance(0.6),
                'buys' => $profile !== 'prospect',
            ];
        }

        return $this->customers = $customers;
    }

    /**
     * GET /api/v1/providers?vinculocomercial=CLIENTE rows.
     *
     * @return list<array<string, mixed>>
     */
    public function providers(): array
    {
        return array_map(fn (array $customer) => [
            'identificacion' => $customer['document'],
            'tipodocumento' => 'CC',
            'nombre' => $customer['name'],
            'ciudad' => $customer['city'],
            'telefonocelular' => $customer['phone'],
            'contactoemail' => $customer['email'],
            'vinculocomercial' => 'CLIENTE',
            'activo' => true,
        ], $this->customers());
    }

    /**
     * The invoices (GET /api/v1/invoices/?id=N, keyed by N, in date order) and the
     * reminders the journeys would have produced for them.
     *
     * @param  Closure(string $journey, string $document): bool  $inControl  whether the customer is in the journey's control group
     * @return array{invoices: array<int, array<string, mixed>>, reminders: list<Reminder>}
     */
    public function history(Closure $inControl): array
    {
        $catalog = collect(self::catalog())->keyBy('code')->all();
        /** @var list<array{at: CarbonImmutable, document: string|null, lines: array<string, int>}> $sales */
        $sales = [];
        $reminders = [];
        $remindersFrom = $this->today->subMonths(self::REMINDERS_MONTHS);

        foreach ($this->customers() as $customer) {
            if (! $customer['buys']) {
                continue;
            }
            foreach ($this->timeline($customer, $catalog, $inControl, $remindersFrom, $reminders) as $sale) {
                $sales[] = $sale;
            }
        }
        // Walk-in customers without an id: eSuite's "consumidor final".
        $from = $this->today->subMonths(self::MONTHS);
        for ($day = $from; $day->lt($this->today); $day = $day->addDay()) {
            for ($n = $this->random->getInt(0, 2); $n > 0; $n--) {
                $code = $this->pick(['DM-SNK-001', 'DM-SNK-002', 'DM-SNK-003', 'DM-HIG-003', 'DM-ACC-004', 'DM-ALG-001', 'DM-ALP-001', 'DM-ARE-002']);
                $sales[] = ['at' => $this->atStoreHours($day), 'document' => null, 'lines' => [$code => $this->random->getInt(1, 2)]];
            }
        }

        usort($sales, fn (array $a, array $b) => [$a['at']->getTimestamp(), $a['document'] ?? ''] <=> [$b['at']->getTimestamp(), $b['document'] ?? '']);
        $customers = collect($this->customers())->keyBy('document');
        $invoices = [];
        foreach ($sales as $index => $sale) {
            $id = $index + 1;
            $customer = $sale['document'] === null ? null : $customers[$sale['document']];
            $invoices[$id] = $this->invoice($id, $sale['at'], $customer, $sale['lines'], $catalog);
        }

        return ['invoices' => $invoices, 'reminders' => $reminders];
    }

    /**
     * @param  Customer  $customer
     * @param  array<string, Item>  $catalog
     * @param  Closure(string, string): bool  $inControl
     * @param  list<Reminder>  $reminders
     * @return list<array{at: CarbonImmutable, document: string, lines: array<string, int>}>
     */
    private function timeline(array $customer, array $catalog, Closure $inControl, CarbonImmutable $remindersFrom, array &$reminders): array
    {
        $profile = $customer['profile'];
        $document = $customer['document'];
        $days = self::MONTHS * 30;

        if ($profile === 'occasional' || $profile === 'one_time') {
            $count = $profile === 'one_time' ? 1 : $this->random->getInt(2, 4);
            $sales = [];
            for ($i = 0; $i < $count; $i++) {
                $at = $this->atStoreHours($this->today->subDays($this->random->getInt(1, $days)));
                $lines = $profile === 'one_time'
                    ? [$this->food($customer) => 1, ...$this->extras($customer, 0.4)]
                    : $this->extras($customer, 1.0);
                $sales[] = ['at' => $at, 'document' => $document, 'lines' => $lines === [] ? ['DM-SNK-001' => 1] : $lines];
            }

            return $sales;
        }

        $food = $this->food($customer);
        $cycle = (int) $catalog[$food]['cycle'];
        // Other recurring products bought along with the food when due.
        $companions = [];
        if (str_contains($customer['species'], 'Gato')) {
            if ($this->chance(0.7)) {
                $companions[$this->pick(['DM-ARE-001', 'DM-ARE-002'])] = null;
            }
            if ($this->chance(0.35)) {
                $companions['DM-ANT-002'] = null;
            }
        }
        if (str_contains($customer['species'], 'Perro')) {
            if ($this->chance(0.35)) {
                $companions['DM-ANT-001'] = null;
            }
            if ($this->chance(0.25)) {
                $companions['DM-HIG-001'] = null;
            }
            if ($this->chance(0.25)) {
                $companions['DM-ANT-003'] = null;
            }
        }
        // A share of the loyal customers moved to a substitute of the same group.
        $switchTo = null;
        $group = $catalog[$food]['group'];
        $substitutes = array_values(array_filter(array_keys($catalog), fn ($code) => $code !== $food && $catalog[$code]['group'] === $group));
        if ($substitutes !== [] && $this->chance(0.15)) {
            $switchTo = $this->pick($substitutes);
        }

        // The customer's own rhythm: the bag lasts more or less depending on the pets.
        $rhythm = max(7, (int) round($cycle * ($profile === 'loyal' ? $this->float(1.0, 1.25) : $this->float(1.15, 1.6))));
        $start = match ($profile) {
            'new' => $this->random->getInt(10, 90),
            'loyal', 'churned' => $this->random->getInt((int) ($days * 0.6), $days),
            default => $this->random->getInt((int) ($days * 0.35), $days),
        };
        $stopAgo = match ($profile) {
            'churned' => $this->random->getInt(100, 240),
            'at_risk' => $rhythm + $this->random->getInt(20, 55),
            default => 0,
        };
        $at = $this->atStoreHours($this->today->subDays($start));
        $sales = [];
        $orders = 0;
        $maxOrders = $profile === 'churned' ? $this->random->getInt(2, 6) : PHP_INT_MAX;

        while ($at->lt($this->today) && $orders < $maxOrders) {
            $current = ($switchTo !== null && $orders >= 3) ? $switchTo : $food;
            $lines = [$current => $this->quantity($customer)];
            foreach ($companions as $code => $due) {
                if ($due === null || $at->gte($due->subDays(5))) {
                    $lines[$code] = 1;
                    $companions[$code] = $at->addDays((int) $catalog[$code]['cycle']);
                }
            }
            $lines += $this->extras($customer, 0.3);
            $sales[] = ['at' => $at, 'document' => $document, 'lines' => $lines];
            $orders++;

            // Left alone, people often come back later than their rhythm says.
            $next = $this->atStoreHours($at->startOfDay()->addDays(max(7, (int) round($rhythm * $this->float(0.85, 1.6)))));

            // Reminders of this cycle (journeys "3 días antes" and "día estimado"), on the
            // date the CRM estimates from the customer's own rhythm.
            $estimated = $at->startOfDay()->addDays($rhythm);
            foreach ([['reposicion-3-dias-antes', -3, 0.35], ['reposicion-dia-estimado', 0, 0.2]] as [$journey, $offset, $lift]) {
                $scheduled = $estimated->addDays($offset)->setTime(9, 0);
                if (! $customer['consent'] || $scheduled->lt($remindersFrom) || $scheduled->gte($this->today) || $next->lte($scheduled)) {
                    continue;
                }
                $control = $inControl($journey, $document);
                if (! $control && $this->chance($lift)) {
                    // The reminder brought the customer back within the conversion window.
                    $next = $this->atStoreHours($scheduled->startOfDay()->addDays($this->random->getInt(0, 9)));
                    if ($next->lte($scheduled)) {
                        $next = $scheduled->addHours($this->random->getInt(1, 8));
                    }
                }
                $reminders[] = [
                    'journey' => $journey,
                    'document' => $document,
                    'product' => $current,
                    'anchor' => $at->format('Y-m-d\TH:i:s'),
                    'scheduled' => $scheduled->format('Y-m-d\TH:i:s'),
                    'status' => $control ? 'suppressed' : $this->weighted(['delivered' => 65, 'replied' => 25, 'sent' => 10]),
                ];
            }

            if ($stopAgo > 0 && $next->gt($this->today->subDays($stopAgo))) {
                break;
            }
            $at = $next;
        }

        return $sales;
    }

    /**
     * @param  Customer|null  $customer
     * @param  array<string, int>  $lines  product code → quantity
     * @param  array<string, Item>  $catalog
     * @return array<string, mixed>
     */
    private function invoice(int $id, CarbonImmutable $at, ?array $customer, array $lines, array $catalog): array
    {
        // Prices went up about 4 % four months ago.
        $increase = $at->gte($this->today->subMonths(4)) ? 1.04 : 1.0;
        $rows = [];
        foreach ($lines as $code => $quantity) {
            $unit = (int) (round($catalog[$code]['price'] * $increase / 100) * 100);
            $rows[] = ['codigo' => $code, 'descripcion' => $catalog[$code]['name'], 'cantidad' => $quantity, 'valorunidad' => $unit, 'valortotal' => $unit * $quantity];
        }
        $total = array_sum(array_column($rows, 'valortotal'));
        $consecutive = 10_000 + $id;

        $invoice = [
            'esuite_invoice_id' => $id,
            'prefijo' => self::INVOICE_PREFIX,
            'consecutivo' => $consecutive,
            'numero_factura' => self::INVOICE_PREFIX.$consecutive,
            'cufe' => null,
            'recibo' => [
                'fecha' => $at->format('Y-m-d\TH:i:s'),
                'total' => $total,
                'descuento' => 0,
                'impuestos' => round($total - $total / 1.19, 2),
                'tercero' => $customer === null
                    ? ['nombre' => 'CONSUMIDOR FINAL', 'identificacion' => self::FINAL_CONSUMER]
                    : ['nombre' => $customer['name'], 'identificacion' => $customer['document'], 'telefono' => $customer['phone'], 'email' => $customer['email']],
                'lineas' => $rows,
            ],
        ];
        // A few voided invoices, as eSuite marks them.
        if ($this->chance(0.015)) {
            $invoice['estado'] = 'ANULADA';
        }

        return $invoice;
    }

    /** @param Customer $customer */
    private function food(array $customer): string
    {
        $pet = $customer['pets'][0];
        if ($pet['especie'] === 'Gato') {
            return match ($pet['etapa_vida']) {
                'Cachorro' => 'DM-ALG-004',
                default => $this->weighted(['DM-ALG-001' => 35, 'DM-ALG-002' => 35, 'DM-ALG-003' => 15, 'DM-ALG-005' => 15]),
            };
        }

        return match (true) {
            $pet['etapa_vida'] === 'Cachorro' => 'DM-ALP-005',
            $pet['etapa_vida'] === 'Senior' => 'DM-ALP-006',
            in_array($pet['tamano'], ['Mini', 'Pequeño'], true) => 'DM-ALP-001',
            $pet['tamano'] === 'Mediano' => $this->weighted(['DM-ALP-002' => 60, 'DM-ALP-004' => 40]),
            default => 'DM-ALP-003',
        };
    }

    /**
     * @param  Customer  $customer
     * @return array<string, int>
     */
    private function extras(array $customer, float $probability): array
    {
        if (! $this->chance($probability)) {
            return [];
        }
        $dog = ['DM-SNK-001', 'DM-SNK-002', 'DM-ACC-004', 'DM-ACC-005', 'DM-HIG-002'];
        $cat = ['DM-SNK-003', 'DM-ACC-003'];
        $any = ['DM-HIG-002', 'DM-HIG-003', 'DM-ACC-001', 'DM-ACC-002'];
        $pool = [...$any, ...(str_contains($customer['species'], 'Perro') ? $dog : []), ...(str_contains($customer['species'], 'Gato') ? $cat : [])];
        $lines = [];
        for ($n = $this->random->getInt(1, 2); $n > 0; $n--) {
            $code = $this->pick($pool);
            $lines[$code] = str_starts_with($code, 'DM-SNK') ? $this->random->getInt(1, 3) : 1;
        }

        return $lines;
    }

    /** @param Customer $customer */
    private function quantity(array $customer): int
    {
        return count($customer['pets']) >= 3 && $this->chance(0.4) ? 2 : 1;
    }

    /** @return list<Pet> */
    private function pets(string $species): array
    {
        $kinds = match ($species) {
            'Perro' => array_fill(0, $this->weightedInt([1 => 70, 2 => 25, 3 => 5]), 'Perro'),
            'Gato' => array_fill(0, $this->weightedInt([1 => 60, 2 => 30, 3 => 10]), 'Gato'),
            default => ['Perro', 'Gato'],
        };
        $pets = [];
        foreach ($kinds as $kind) {
            $ageDays = $this->weighted(['puppy' => 12, 'young' => 20, 'adult' => 50, 'senior' => 18]);
            $days = match ($ageDays) {
                'puppy' => $this->random->getInt(60, 330),
                'young' => $this->random->getInt(365, 730),
                'adult' => $this->random->getInt(731, 2555),
                default => $this->random->getInt(2556, 4700),
            };
            $breeds = $kind === 'Perro' ? self::DOG_BREEDS : self::CAT_BREEDS;
            [$breed, $size] = $this->pick($breeds);
            $pets[] = [
                'nombre' => $this->pick(self::PET_NAMES),
                'especie' => $kind,
                'raza' => $breed,
                'tamano' => $size,
                'fecha_nacimiento' => $this->today->subDays($days)->toDateString(),
                'etapa_vida' => match (true) {
                    $days < 365 => 'Cachorro',
                    $days < ($kind === 'Gato' ? 3650 : 2555) => 'Adulto',
                    default => 'Senior',
                },
            ];
        }

        return $pets;
    }

    private function atStoreHours(CarbonImmutable $day): CarbonImmutable
    {
        return $day->startOfDay()->setTime($this->random->getInt(8, 19), $this->random->getInt(0, 59), $this->random->getInt(0, 59));
    }

    private function chance(float $probability): bool
    {
        return $this->random->getFloat(0, 1) < $probability;
    }

    private function float(float $min, float $max): float
    {
        return $this->random->getFloat($min, $max);
    }

    /**
     * @template T
     *
     * @param  array<int, T>  $values
     * @return T
     */
    private function pick(array $values): mixed
    {
        return $values[$this->random->getInt(0, count($values) - 1)];
    }

    /** @param array<string, int> $weights */
    private function weighted(array $weights): string
    {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $value => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return (string) $value;
            }
        }

        return (string) array_key_last($weights);
    }

    /** @param array<int, int> $weights */
    private function weightedInt(array $weights): int
    {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $value => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $value;
            }
        }

        return (int) array_key_last($weights);
    }

    private function slug(string $text): string
    {
        $ascii = strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u']);

        return preg_replace('/[^a-z.]/', '', $ascii) ?? 'cliente';
    }

    private const FIRST_NAMES = ['Ana', 'Andrés', 'Camila', 'Carlos', 'Carolina', 'Daniel', 'Diana', 'Felipe', 'Gabriela', 'Javier', 'Juliana', 'Laura', 'Luisa', 'Manuel', 'María', 'Mateo', 'Natalia', 'Paula', 'Santiago', 'Sara', 'Sebastián', 'Sofía', 'Valentina', 'Valeria', 'Alejandro', 'Catalina', 'David', 'Isabel', 'Jorge', 'Lucía', 'Mariana', 'Nicolás', 'Óscar', 'Patricia', 'Ricardo', 'Tatiana'];

    private const LAST_NAMES = ['Gómez', 'Rodríguez', 'Martínez', 'López', 'García', 'Pérez', 'Hernández', 'Sánchez', 'Ramírez', 'Torres', 'Díaz', 'Moreno', 'Vargas', 'Rojas', 'Castro', 'Jiménez', 'Ortiz', 'Suárez', 'Restrepo', 'Cárdenas', 'Ospina', 'Salazar', 'Mejía', 'Quintero'];

    private const PET_NAMES = ['Luna', 'Max', 'Rocky', 'Lola', 'Toby', 'Kira', 'Simba', 'Nala', 'Coco', 'Bruno', 'Milo', 'Mía', 'Thor', 'Canela', 'Zeus', 'Lucas', 'Chispa', 'Oreo', 'Michi', 'Pelusa', 'Tom', 'Garfield', 'Manchas', 'Princesa', 'Rufo', 'Pancho', 'Hachi', 'Lupe'];

    /** @var list<array{0: string, 1: string}> */
    private const DOG_BREEDS = [['Criollo', 'Mediano'], ['Labrador', 'Grande'], ['Golden Retriever', 'Grande'], ['French Poodle', 'Pequeño'], ['Schnauzer', 'Pequeño'], ['Shih Tzu', 'Mini'], ['Pug', 'Pequeño'], ['Beagle', 'Mediano'], ['Pastor Alemán', 'Grande'], ['Yorkshire', 'Mini'], ['Border Collie', 'Mediano'], ['Pitbull', 'Mediano']];

    /** @var list<array{0: string, 1: string}> */
    private const CAT_BREEDS = [['Criollo', 'Mediano'], ['Siamés', 'Mediano'], ['Persa', 'Mediano'], ['Angora', 'Mediano'], ['Bengalí', 'Mediano']];
}
