<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Order;
use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Actions\SyncFromEsuite;
use App\Domain\Integrations\Esuite\EsuiteMapper;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\IntegrationRun;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
| eSuite (Holanda Pets' ERP): read-only pull of catalog, customers and
| invoices, plus live stock and prices. All data here is fictitious.
*/

const ESUITE = 'https://esuite.example.com';

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
    Sleep::fake();
    $this->throttle = [];
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->logins = 0;
    // Invoices 1, 2, 4 and 6 exist; 3 and 5 are gaps; 6 is an anonymous sale.
    $this->invoices = [
        1 => esuiteInvoice('FE1', '2026-09-01', '1010', 'Ana Prueba', [['ALI-1', 1, 150000]]),
        2 => esuiteInvoice('FE2', '2026-10-01', '1010', 'Ana Prueba', [['ALI-1', 1, 150000], ['SNK-1', 2, 12000]]),
        4 => esuiteInvoice('FE4', '2026-10-15', '2020', 'Beto Ficticio', [['ALI-2', 1, 98000]]),
        6 => esuiteInvoice('FE6', '2026-11-01', '222222222222', 'CONSUMIDOR FINAL', [['SNK-1', 1, 12000]]),
    ];
    $this->expireTokenOnce = false;
    $this->priceLists = [7 => 140000]; // list id → price with tax; ALI-2 is not in any
    $this->throttleInvoice = function (int $id) {
        // A negative number means "always".
        if ($this->throttle[$id] > 0) {
            $this->throttle[$id]--;
        }

        return Http::response(['detail' => 'Too Many Requests'], 429, ['Retry-After' => '3']);
    };

    // Like eSuite: null without listaprecio_id, empty when the list has no price for the product.
    $this->listed = function (string $code, array $query): ?array {
        if (! isset($query['listaprecio_id'])) {
            return null;
        }
        $id = (int) $query['listaprecio_id'];
        if (! isset($this->priceLists[$id]) || $code === 'ALI-2') {
            return [];
        }

        return [['listaprecio_id' => $id, 'nombre' => 'Lista '.$id, 'valorventa' => '117647.06', 'valorventa_con_impuestos' => $this->priceLists[$id].'.00', 'maxtasadesc' => null]];
    };

    Http::fake([ESUITE.'/*' => function (HttpRequest $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if ($path === '/api/v1/auth/login') {
            $this->logins++;

            return $request['username'] === 'crm@example.com' && $request['password'] === 'secreto'
                ? Http::response(['access_token' => 'jwt-'.$this->logins, 'token_type' => 'bearer', 'expires_in' => 3600])
                : Http::response(['detail' => 'bad'], 401);
        }
        if ($request->header('X-API-Key')[0] !== 'sk_test' || ! str_starts_with($request->header('Authorization')[0], 'Bearer jwt-')) {
            return Http::response(['detail' => 'unauthorized'], 403);
        }
        if ($this->expireTokenOnce) {
            $this->expireTokenOnce = false;

            return Http::response(['detail' => 'expired'], 401);
        }

        return match (true) {
            $path === '/api/v1/items' => Http::response(esuitePage((int) $query['page'], array_map(fn ($rows) => array_map(fn ($row) => [...$row, 'listas_precio' => ($this->listed)($row['codigointerno'] ?? '', $query)], $rows), [
                1 => [esuiteItem('ALI-1', 'AGILITY GOLD GATOS X 1.5 KG', 'GATO'), esuiteItem('ALI-2', 'CHUNKY ADULTO X 4 KG', 'PERRO')],
                2 => [esuiteItem('SNK-1', 'SNACK DENTAL', 'PERRO'), ['nombre' => 'sin código']],
            ]))),
            $path === '/api/v1/providers' => Http::response(esuitePage((int) $query['page'], [1 => [
                ['identificacion' => '1010', 'tipodocumento' => 'CC', 'nombre' => 'Ana Prueba', 'ciudad' => 'Bogotá', 'telefonocelular' => '3000000001', 'contactoemail' => 'ana@example.com', 'activo' => true],
                ['identificacion' => '3030', 'tipodocumento' => 'CC', 'nombre' => 'Carla Sin Compras', 'ciudad' => 'Chía', 'telefonocelular' => '3000000003', 'contactoemail' => 'no-es-correo'],
                ['nombre' => 'Sin documento'],
            ]])),
            $path === '/api/v1/invoices/' && ($this->throttle[(int) $query['id']] ?? 0) !== 0 => ($this->throttleInvoice)((int) $query['id']),
            $path === '/api/v1/invoices/' => isset($this->invoices[(int) $query['id']])
                ? Http::response($this->invoices[(int) $query['id']])
                : Http::response(['detail' => 'Factura no encontrada'], 404),
            $path === '/api/v1/inventory/stock' => Http::response(['data' => [['codigointerno' => $query['codigointerno'], 'bodega_id' => 3, 'lote' => 'A', 'saldo' => 4], ['codigointerno' => $query['codigointerno'], 'bodega_id' => 3, 'lote' => 'B', 'saldo' => 2]]]),
            str_starts_with($path, '/api/v1/items/') => basename($path) === 'NOPE'
                ? Http::response(['detail' => 'no'], 404)
                : Http::response([...esuiteItem(basename($path), 'X', 'GATO'), 'stock_total' => 9, 'listas_precio' => ($this->listed)(basename($path), $query)]),
            default => Http::response(['detail' => 'not found'], 404),
        };
    }]);
});

function esuitePage(int $page, array $pages): array
{
    return ['page' => $page, 'per_page' => 500, 'total_pages' => count($pages), 'has_next' => isset($pages[$page + 1]), 'has_prev' => $page > 1, 'data' => $pages[$page] ?? []];
}

function esuiteItem(string $code, string $name, string $species): array
{
    return [
        'codigointerno' => $code, 'codigo_barras' => '77'.$code, 'nombre' => $name, 'categoria' => 'ALIMENTO SECO',
        'categoria_ruta' => ['ALIMENTOS', 'ALIMENTO SECO'], 'etiquetas' => [['nombre' => $species, 'tipo' => 'ESPECIE']],
        'precio_venta' => 126050.42, 'precio_venta_con_impuestos' => 150000, 'tasa_impuesto_total' => 19, 'marca' => null,
    ];
}

/** @param list<array{0: string, 1: int, 2: int}> $lines */
function esuiteInvoice(string $number, string $date, string $document, string $name, array $lines): array
{
    return [
        'esuite_invoice_id' => (int) substr($number, 2), 'prefijo' => 'FE', 'consecutivo' => (int) substr($number, 2), 'numero_factura' => $number, 'cufe' => 'abc',
        'recibo' => [
            'fecha' => $date.'T10:00:00', 'total' => array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines)), 'descuento' => 0, 'impuestos' => 0,
            'tercero' => ['nombre' => $name, 'identificacion' => $document, 'direccion' => 'Calle 1', 'telefono' => '30000'.$document, 'email' => strtolower(explode(' ', $name)[0]).'@example.com'],
            'lineas' => array_map(fn ($l) => ['codigo' => $l[0], 'descripcion' => 'Producto '.$l[0], 'cantidad' => $l[1], 'valorunidad' => $l[2], 'valortotal' => $l[1] * $l[2]], $lines),
        ],
    ];
}

function configureEsuite(object $test, array $overrides = []): void
{
    ($test->api)()->putJson('/api/integrations/connector', [
        'provider' => 'esuite', 'status' => 'active', 'product_key' => 'external_id',
        'base_url' => ESUITE.'/', 'api_key' => 'sk_test', 'username' => 'crm@example.com', 'password' => 'secreto',
        'warehouse_id' => 3, 'price_list_id' => 7,
        ...$overrides,
    ])->assertOk();
}

it('stores the eSuite connection without ever returning the credentials', function () {
    ($this->api)()->putJson('/api/integrations/connector', ['provider' => 'esuite', 'status' => 'active', 'product_key' => 'sku', 'base_url' => ESUITE])
        ->assertUnprocessable()->assertJsonValidationErrors('api_key');
    ($this->api)()->putJson('/api/integrations/connector', ['provider' => 'esuite', 'status' => 'active', 'product_key' => 'sku', 'base_url' => 'ftp://esuite.example.com', 'api_key' => 'k', 'username' => 'u', 'password' => 'p'])
        ->assertUnprocessable()->assertJsonValidationErrors('base_url');

    configureEsuite($this);
    $shown = ($this->api)()->getJson('/api/integrations/connector')->assertOk()
        ->assertJsonPath('data.provider', 'esuite')
        ->assertJsonPath('data.base_url', ESUITE)
        ->assertJsonPath('data.esuite_credentials_configured', true)
        ->assertJsonPath('data.product_key', 'external_id');
    expect($shown->getContent())->not->toContain('secreto')->not->toContain('sk_test');

    // Saving again with blank secrets keeps them.
    configureEsuite($this, ['api_key' => null, 'username' => null, 'password' => null]);
    $credentials = asTenant($this->tenant, fn () => Integration::query()->sole()->credentials);
    expect($credentials)->toMatchArray(['api_key' => 'sk_test', 'username' => 'crm@example.com', 'password' => 'secreto']);
});

it('pulls catalog, customers and invoices, reading only', function () {
    configureEsuite($this);

    expect(asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--max' => 20])))->toBe(0);

    asTenant($this->tenant, function () {
        $food = Product::query()->where('source', 'esuite')->where('external_id', 'ALI-1')->sole();
        expect($food->name)->toBe('AGILITY GOLD GATOS X 1.5 KG')
            ->and($food->presentation)->toBe('1.5 KG')
            ->and($food->category)->toBe('ALIMENTO SECO')
            ->and($food->attributes['species'])->toBe(['GATO'])
            ->and($food->attributes['category_path'])->toBe('ALIMENTOS > ALIMENTO SECO')
            ->and(Product::query()->where('source', 'esuite')->count())->toBe(3);

        $ana = Account::query()->where('document_number', '1010')->sole();
        expect($ana->zone)->toBe('Bogotá')
            ->and($ana->email)->toBe('ana@example.com')
            ->and($ana->phone)->toBe('3000000001')
            ->and($ana->document_type)->toBe('cc')
            ->and(Account::query()->where('document_number', '3030')->sole()->email)->toBeNull()
            ->and(Account::query()->count())->toBe(3); // Ana, Carla, Beto (from his invoice)

        $orders = Order::query()->where('source', 'esuite')->orderBy('occurred_at')->get();
        expect($orders->pluck('external_id')->all())->toBe(['FE1', 'FE2', 'FE4', 'FE6'])
            ->and($orders->where('account_id', $ana->id)->count())->toBe(2)
            ->and($orders->firstWhere('external_id', 'FE6')->account_id)->toBeNull() // consumidor final
            ->and($orders->firstWhere('external_id', 'FE2')->items()->count())->toBe(2)
            ->and((float) $orders->firstWhere('external_id', 'FE2')->total)->toBe(174000.0)
            ->and($orders->firstWhere('external_id', 'FE2')->source_payload)->not->toHaveKey('recibo');

        $integration = Integration::query()->sole();
        expect($integration->config['cursors']['last_invoice_id'])->toBe(6)
            ->and($integration->config['cursors']['items_since'])->toBe(now()->toIso8601String())
            ->and($integration->last_error)->toBeNull()
            ->and(IntegrationRun::query()->orderBy('id')->pluck('operation')->all())->toBe(['esuite_products', 'esuite_customers', 'esuite_invoices']);
    });

    // One login reused for every call, and nothing but GET besides it.
    expect($this->logins)->toBe(1);
    Http::assertNotSent(fn (HttpRequest $request) => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/auth/login'));
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/items?') && str_contains($request->url(), 'per_page=500') && ! str_contains($request->url(), 'updated_since'));
});

it('continues from the cursors and does not duplicate', function () {
    configureEsuite($this);
    asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'products,invoices', '--max' => 20]));

    $this->invoices[8] = esuiteInvoice('FE8', '2026-12-01', '2020', 'Beto Ficticio', [['ALI-2', 2, 98000]]);
    Carbon::setTestNow('2026-12-09 13:40:00');
    asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'products,invoices', '--max' => 20]));

    // Local time of the tenant (Bogotá, UTC-5) without a zone, 10 minutes before the last pass: eSuite refuses zones.
    Http::assertSent(fn (HttpRequest $request) => str_contains(urldecode($request->url()), 'updated_since=2026-12-09T06:50:00'));
    // The second run starts after the last invoice found (6), not from the start.
    $firstInvoiceAsked = Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/invoices/?id=1'));
    expect($firstInvoiceAsked)->toHaveCount(1);
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/invoices/?id=7'));
    asTenant($this->tenant, function () {
        expect(Order::query()->where('source', 'esuite')->count())->toBe(5)
            ->and(Product::query()->where('source', 'esuite')->count())->toBe(3)
            ->and(Integration::query()->sole()->config['cursors']['last_invoice_id'])->toBe(8);
    });
});

it('asks for a new token once when eSuite answers 401', function () {
    configureEsuite($this);
    asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'products']));
    expect($this->logins)->toBe(1);

    $this->expireTokenOnce = true;
    asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'products']));
    expect($this->logins)->toBe(2)
        ->and(asTenant($this->tenant, fn () => Integration::query()->sole()->last_error))->toBeNull();
});

it('records the failure without breaking when eSuite refuses the login', function () {
    configureEsuite($this, ['password' => 'equivocada']);

    expect(asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'invoices'])))->toBe(1);
    asTenant($this->tenant, function () {
        expect(Integration::query()->sole()->last_error)->toContain('rechazó el inicio de sesión')
            ->and(Order::query()->count())->toBe(0)
            ->and(IntegrationRun::query()->sole()->errors)->not->toBeEmpty();
    });
});

it('answers stock and prices live from eSuite', function () {
    configureEsuite($this);

    ($this->api)()->postJson('/api/integrations/connector/test', ['key' => 'ALI-1'])->assertOk()
        ->assertJsonPath('data.ok', true)
        ->assertJsonPath('data.quantity', 6) // two lots in warehouse 3
        ->assertJsonPath('data.price', 140000)
        ->assertJsonPath('data.list_price', 150000);

    configureEsuite($this, ['warehouse_id' => null, 'price_list_id' => null]);
    ($this->api)()->postJson('/api/integrations/connector/test', ['key' => 'ALI-1'])
        ->assertJsonPath('data.quantity', 9)
        ->assertJsonPath('data.price', 140000); // no list configured: the first one with prices
    ($this->api)()->postJson('/api/integrations/connector/test', ['key' => 'ALI-2'])
        ->assertJsonPath('data.price', 150000); // not in the list: its normal price
    ($this->api)()->postJson('/api/integrations/connector/test', ['key' => 'NOPE'])
        ->assertJsonPath('data.ok', true)->assertJsonPath('data.found', false);
});

it('uses the normal price when eSuite has no price lists', function () {
    $this->priceLists = [];
    configureEsuite($this, ['price_list_id' => null]);

    foreach ([1, 2] as $time) {
        ($this->api)()->postJson('/api/integrations/connector/test', ['key' => 'ALI-1'])->assertJsonPath('data.price', 150000);
    }
    // The search is remembered, not repeated on every price.
    expect(Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), 'per_page=50&') || str_ends_with($request->url(), 'per_page=50')))->toHaveCount(20);
});

it('syncs products with the first price list and reads all of them again when the list changes', function () {
    $this->priceLists = [5 => 130000, 7 => 140000];
    configureEsuite($this, ['price_list_id' => null]);
    $sync = fn () => asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'products']));
    $price = fn (string $code, string $field = 'price') => asTenant($this->tenant, fn () => (float) Product::query()->where('external_id', $code)->sole()->attributes[$field]);
    $since = fn () => Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), 'updated_since'))->count();

    expect($sync())->toBe(0)
        ->and($price('ALI-1'))->toBe(130000.0)
        ->and($price('ALI-1', 'price_before_tax'))->toBe(117647.06)
        ->and($price('ALI-2'))->toBe(150000.0); // not in the list

    configureEsuite($this, ['price_list_id' => 7]);
    $sync();
    expect($price('ALI-1'))->toBe(140000.0)->and($since())->toBe(0);

    // Same list: back to reading only what changed.
    $sync();
    expect($since())->toBeGreaterThan(0);
});

it('queues a sync from the screen only for a tenant connected to eSuite', function () {
    ($this->api)()->postJson('/api/integrations/esuite/sync')->assertUnprocessable();

    configureEsuite($this);
    ($this->api)()->postJson('/api/integrations/esuite/sync', ['parts' => ['products']])->assertStatus(202);
    expect(asTenant($this->tenant, fn () => Product::query()->where('source', 'esuite')->count()))->toBe(3);
    ($this->api)()->postJson('/api/integrations/esuite/sync', ['parts' => ['everything']])->assertUnprocessable();

    // Another tenant neither sees the data nor can trigger this connection.
    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    actingInTenant(ownerOf($other), $other)->postJson('/api/integrations/esuite/sync')->assertUnprocessable();
    actingInTenant(ownerOf($other), $other)->getJson('/api/integrations/connector')->assertJsonPath('data.provider', 'snapshot');
    expect(asTenant($other, fn () => Product::query()->count()))->toBe(0);
});

it('skips tenants without eSuite in the scheduled command', function () {
    expect(asTenant($this->tenant, fn () => Artisan::call('esuite:sync')))->toBe(0);
    Http::assertNothingSent();
});

it('reads the presentation from the product name', function (string $name, ?string $expected) {
    expect((new EsuiteMapper)->presentation($name))->toBe($expected);
})->with([
    ['AGILITY GOLD GATOS X 1.5 KG', '1.5 KG'],
    ['CHUNKY ADULTO X 4KG', '4 KG'],
    ['ARENA X 10 LB', '10 LB'],
    ['SHAMPOO X 250 ML', '250 ML'],
    ['SNACK DENTAL', null],
]);

it('records the progress of a run while it works', function () {
    configureEsuite($this);
    $seen = [];
    $integration = asTenant($this->tenant, fn () => Integration::query()->sole());
    asTenant($this->tenant, function () use ($integration, &$seen) {
        app(SyncFromEsuite::class)->handle(
            $integration, ['products'], progress: function () use (&$seen) {
                $run = IntegrationRun::query()->latest('id')->first();
                $seen[] = [$run->read, $run->finished_at];
            },
        );
    });
    // After the first page the run already shows what was read, and it is still open.
    expect($seen[0][0])->toBe(2)->and($seen[0][1])->toBeNull();
    expect(asTenant($this->tenant, fn () => IntegrationRun::query()->sole()->finished_at))->not->toBeNull();
});

it('waits and retries when eSuite limits the requests (429)', function () {
    configureEsuite($this);
    $this->throttle = [2 => 2]; // invoice 2 is refused twice, then answers

    expect(asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'invoices', '--max' => 20])))->toBe(0);

    asTenant($this->tenant, fn () => expect(Order::query()->where('source', 'esuite')->count())->toBe(4));
    Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 3.0, times: 2); // the Retry-After sent
});

it('keeps what it read and where it stopped when eSuite keeps refusing', function () {
    configureEsuite($this);
    $this->throttle = [4 => -1]; // from invoice 4 on, always 429

    expect(asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'invoices', '--max' => 20])))->toBe(1);

    asTenant($this->tenant, function () {
        $integration = Integration::query()->sole();
        expect(Order::query()->where('source', 'esuite')->pluck('external_id')->sort()->values()->all())->toBe(['FE1', 'FE2'])
            ->and($integration->config['cursors']['last_invoice_id'])->toBe(2)
            ->and($integration->last_error)->toContain('429');
        $run = IntegrationRun::query()->sole();
        expect($run->read)->toBe(2)->and($run->created)->toBe(2);
    });

    // The next run continues from invoice 3 once eSuite answers again.
    $this->throttle = [];
    asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'invoices', '--max' => 20]));
    asTenant($this->tenant, fn () => expect(Order::query()->where('source', 'esuite')->count())->toBe(4));
});

it('does not duplicate customers by document and keeps what the team already filled in', function () {
    configureEsuite($this);
    asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Ana (manual)', 'document_number' => '1010', 'email' => 'ana.manual@example.com']));
    asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Dup 1', 'document_number' => '3.030']));
    asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Dup 2', 'document_number' => '3030']));

    asTenant($this->tenant, fn () => Artisan::call('esuite:sync', ['--only' => 'customers']));

    asTenant($this->tenant, function () {
        $ana = Account::query()->where('document_number', '1010')->sole();
        expect($ana->name)->toBe('Ana (manual)')
            ->and($ana->email)->toBe('ana.manual@example.com') // the team's value wins
            ->and($ana->phone)->toBe('3000000001') // what was empty is filled
            ->and(Account::query()->count())->toBe(3); // nobody created twice; 3030 is ambiguous and left alone
        $run = IntegrationRun::query()->where('operation', 'esuite_customers')->sole();
        expect($run->failed)->toBe(2); // the ambiguous one and the row without a document
    });
});

it('starts eSuite customers with email as preferred channel and keeps the one the team chose', function () {
    configureEsuite($this);
    asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Ana (manual)', 'document_number' => '1010', 'preferred_channel' => 'whatsapp']));

    asTenant($this->tenant, fn () => Artisan::call('esuite:sync'));

    asTenant($this->tenant, function () {
        expect(Account::query()->where('document_number', '1010')->sole()->preferred_channel)->toBe('whatsapp')
            ->and(Account::query()->where('document_number', '!=', '1010')->whereNotNull('document_number')->pluck('preferred_channel')->unique()->all())->toBe(['email']);
    });
});

it('works out the DIAN check digit from the document number on every save', function () {
    asTenant($this->tenant, function () {
        $account = Account::query()->create(['type' => 'person', 'name' => 'Luis', 'document_number' => '1107091203']);
        expect($account->refresh()->verification_digit)->toBe('7');
        $account->update(['document_number' => '900.196.587']);
        expect($account->refresh()->verification_digit)->toBe('7');
        $account->update(['document_number' => 'PA12345']);
        expect($account->refresh()->verification_digit)->toBeNull();
    });
});
