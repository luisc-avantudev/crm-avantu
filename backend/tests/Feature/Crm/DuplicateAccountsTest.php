<?php

use App\Domain\Accounts\Actions\DuplicateAccounts;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Order;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Models\CampaignRecipient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'acme', 'plan' => 'enterprise']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->account = fn (string $name, ?string $document, array $extra = []) => asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => $name, 'document_number' => $document, ...$extra]));
});

it('normalizes the document the same way in PHP and in PostgreSQL', function (?string $document, ?string $key) {
    $id = ($this->account)('Ana', $document)->id;

    expect(DuplicateAccounts::key($document))->toBe((string) $key)
        ->and(asTenant($this->tenant, fn () => Account::query()->findOrFail($id)->document_key))->toBe($key);
})->with([
    ['1.020.300', '1020300'], [' 1020300 ', '1020300'], ['900.123.456-7', '9001234567'], ['ab-12ñ', 'AB12'], ['--', null], ['', null], [null, null],
]);

it('warns when an account is created with a document that another one has, and lets the person insist', function () {
    $ana = ($this->account)('Ana Pérez', '1.020.300');
    $body = ['type' => 'person', 'name' => 'Ana P.', 'document_number' => '1020300'];

    ($this->api)()->postJson('/api/accounts', $body)->assertUnprocessable()
        ->assertJsonPath('errors.document_number.0', 'La cuenta «Ana Pérez» ya tiene el documento 1.020.300.');
    ($this->api)()->getJson('/api/accounts/duplicates/check?document_number=1020300')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ana->id);
    ($this->api)()->getJson("/api/accounts/duplicates/check?document_number=1020300&except={$ana->id}")->assertOk()->assertJsonCount(0, 'data');

    ($this->api)()->postJson('/api/accounts', [...$body, 'allow_duplicate_document' => true])->assertCreated();
    // No document, no warning.
    ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Sin documento'])->assertCreated();
    ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Sin documento 2', 'document_number' => null])->assertCreated();
});

it('checks the document on edit only when it changes', function () {
    ($this->account)('Ana', '100');
    $bruno = ($this->account)('Bruno', '200')->id;
    $twin = ($this->account)('Ana repetida', '1-00')->id;

    ($this->api)()->patchJson("/api/accounts/{$bruno}", ['document_number' => '100'])->assertUnprocessable()->assertJsonValidationErrors('document_number');
    ($this->api)()->patchJson("/api/accounts/{$bruno}", ['document_number' => '2.00', 'name' => 'Bruno G.'])->assertOk()->assertJsonPath('data.name', 'Bruno G.');
    ($this->api)()->patchJson("/api/accounts/{$bruno}", ['name' => 'Bruno'])->assertOk();
    ($this->api)()->patchJson("/api/accounts/{$twin}", ['document_number' => '100', 'phone' => '300'])->assertOk();
    ($this->api)()->patchJson("/api/accounts/{$bruno}", ['document_number' => '100', 'allow_duplicate_document' => true])->assertOk();
});

it('lists the repeated documents with the best account to keep first', function () {
    ($this->account)('Ana vieja', '1.020.300');
    $ana = ($this->account)('Ana con compras', '1020300')->id;
    ($this->account)('Única', '555');
    ($this->account)('Sin documento', null);
    ($this->account)('Sin documento 2', null);
    ($this->account)('Consumidor final', '222222222222');
    ($this->account)('Consumidor final 2', '222222222222');
    foreach (['A', 'B', 'C'] as $name) {
        ($this->account)($name, '777');
    }
    asTenant($this->tenant, fn () => Order::query()->create(['source' => 'pos', 'external_id' => 'X-1', 'account_id' => $ana, 'status' => 'completed', 'currency' => 'COP', 'occurred_at' => '2026-12-01 15:00:00', 'subtotal' => 1, 'discount_total' => 0, 'total' => 1, 'source_payload' => []]));

    ($this->api)()->getJson('/api/accounts/duplicates')->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.document_number', '777')->assertJsonCount(3, 'data.0.accounts')
        ->assertJsonPath('data.1.document_number', '1020300')
        ->assertJsonPath('data.1.accounts.0.id', $ana)
        ->assertJsonPath('data.1.accounts.0.orders_count', 1)
        ->assertJsonPath('data.1.accounts.0.last_order_at', '2026-12-01T15:00:00+00:00')
        ->assertJsonPath('data.1.accounts.1.name', 'Ana vieja');
    ($this->api)()->getJson('/api/accounts/duplicates?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 2);
});

it('never compares documents with another company', function () {
    $other = createTenant(['slug' => 'other', 'plan' => 'starter']);
    asTenant($other, function () {
        Account::query()->create(['type' => 'person', 'name' => 'Ajena', 'document_number' => '100']);
        Account::query()->create(['type' => 'person', 'name' => 'Ajena 2', 'document_number' => '100']);
    });

    ($this->api)()->getJson('/api/accounts/duplicates')->assertOk()->assertJsonPath('meta.total', 0);
    ($this->api)()->getJson('/api/accounts/duplicates/check?document_number=100')->assertOk()->assertJsonCount(0, 'data');
    ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Propia', 'document_number' => '100'])->assertCreated();
});

it('asks for the permission to see accounts', function () {
    $user = memberOf($this->tenant);
    asTenant($this->tenant, function () use ($user) {
        $user->syncRoles([]);
    });

    actingInTenant($user, $this->tenant)->getJson('/api/accounts/duplicates')->assertForbidden();
    actingInTenant($user, $this->tenant)->getJson('/api/accounts/duplicates/check?document_number=1')->assertForbidden();
});

it('imports the document and reports the rows whose customer already exists', function () {
    Storage::fake('tenant');
    ($this->account)('Ana Pérez', '1020300');
    $csv = "Nombre,Tipo doc,Cedula\nAna P,Cédula,1.020.300\nBruno,C.C.,555\nBruno G,CC,5-5-5\nCarla,,\n";
    $import = ($this->api)()->post('/api/imports/preview', ['file' => UploadedFile::fake()->createWithContent('clientes.csv', $csv)], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    ($this->api)()->postJson("/api/imports/{$import}/process", ['mapping' => ['account' => ['name' => 'Nombre', 'document_type' => 'Tipo doc', 'document_number' => 'Cedula']]])->assertSuccessful();

    ($this->api)()->getJson("/api/imports/{$import}")->assertOk()
        ->assertJsonPath('data.imported_rows', 2)->assertJsonPath('data.failed_rows', 2)
        ->assertJsonPath('data.errors.0', ['row' => 2, 'message' => 'La cuenta «Ana Pérez» ya tiene el documento 1020300.'])
        ->assertJsonPath('data.errors.1', ['row' => 4, 'message' => 'La cuenta «Bruno» ya tiene el documento 555.']);
    asTenant($this->tenant, fn () => expect(Account::query()->where('name', 'Bruno')->sole()->document_type)->toBe('cc'));
});

it('keeps everything that hangs from the duplicate when two accounts are merged', function () {
    $keep = ($this->account)('Ana', '100')->id;
    $gone = ($this->account)('Ana repetida', '1.00')->id;
    asTenant($this->tenant, function () use ($gone) {
        $now = ['created_at' => now(), 'updated_at' => now()];
        $row = ['tenant_id' => $this->tenant->id, 'account_id' => $gone];
        DB::table('leads')->insert([...$row, ...$now, 'name' => 'Ana', 'source' => 'manual', 'status' => 'converted']);
        $form = DB::table('data_forms')->insertGetId([...$now, 'tenant_id' => $this->tenant->id, 'key' => 'datos', 'name' => 'Datos', 'title' => 'Datos']);
        DB::table('data_form_links')->insert([...$row, ...$now, 'form_id' => $form, 'token' => str_repeat('a', 40), 'expires_at' => now()->addDay()]);
        $campaign = Campaign::query()->create(['name' => 'Navidad', 'channel' => 'whatsapp', 'status' => 'draft'])->id;
        CampaignRecipient::query()->create(['campaign_id' => $campaign, 'account_id' => $gone, 'address' => '573001112233']);
    });
    $opportunity = ($this->api)()->postJson('/api/sales/opportunities', ['account_id' => $gone, 'name' => 'Pedido grande'])->assertCreated()->json('data.id');

    ($this->api)()->postJson("/api/accounts/{$keep}/merge", ['duplicate_account_id' => $gone])->assertOk();

    asTenant($this->tenant, function () use ($keep, $gone, $opportunity) {
        expect(Account::query()->whereKey($gone)->exists())->toBeFalse()
            ->and((int) DB::table('opportunities')->where('id', $opportunity)->value('account_id'))->toBe($keep);
        foreach (['leads', 'data_form_links', 'campaign_recipients'] as $table) {
            expect(DB::table($table)->where('account_id', $keep)->count())->toBe(1);
        }
    });
    ($this->api)()->getJson('/api/accounts/duplicates')->assertJsonPath('meta.total', 0);
});

it('moves every table that points to an account when merging', function () {
    // A new table with account_id must be added to MergeAccounts (or here, when it is rebuilt or moved by a relation).
    $known = [
        'account_activities', 'campaign_recipients', 'communication_messages', 'contact_communication_preferences', 'contacts', 'custom_records', 'data_form_links',
        'leads', 'loyalty_movements', 'opportunities', 'orders', 'quotes', 'repurchase_links', 'stock_reservations',
        // Rebuilt from the purchases of the account that stays.
        'account_product_cycles', 'account_scores', 'segment_memberships',
    ];
    $tables = collect(DB::select("SELECT DISTINCT conrelid::regclass::text AS name FROM pg_constraint WHERE contype = 'f' AND confrelid = 'accounts'::regclass"))->pluck('name')->all();

    expect(array_values(array_diff($tables, $known)))->toBe([]);
});
