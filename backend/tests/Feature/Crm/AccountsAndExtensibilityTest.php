<?php

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'acme', 'plan' => 'starter']);
    $this->owner = ownerOf($this->tenant);
});

it('creates person and organization accounts with contacts and custom fields', function () {
    $api = actingInTenant($this->owner, $this->tenant);
    $api->postJson('/api/field-definitions', ['key' => 'tier', 'label' => 'Nivel', 'type' => 'select', 'options' => ['oro', 'plata'], 'is_required' => true])->assertCreated();

    $api->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana'])->assertUnprocessable()->assertJsonValidationErrors('custom_fields.tier');
    $api->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana', 'custom_fields' => ['tier' => 'bronce']])->assertUnprocessable();

    $person = $api->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana', 'email' => 'ana@example.com', 'custom_fields' => ['tier' => 'oro']])
        ->assertCreated()->json('data.id');
    $company = $api->postJson('/api/accounts', ['type' => 'organization', 'name' => 'Veterinaria Sur', 'custom_fields' => ['tier' => 'plata']])
        ->assertCreated()->json('data.id');

    $api->postJson("/api/accounts/{$company}/contacts", ['first_name' => 'Luis', 'is_primary' => true])->assertCreated();
    $api->postJson("/api/accounts/{$company}/contacts", ['first_name' => 'Marta', 'is_primary' => true])->assertCreated();

    $contacts = $api->getJson("/api/accounts/{$company}/contacts")->assertOk()->json('data');
    expect($contacts)->toHaveCount(2)
        ->and(collect($contacts)->where('is_primary', true)->pluck('first_name')->all())->toBe(['Marta']);

    $api->patchJson("/api/accounts/{$person}", ['custom_fields' => ['tier' => 'plata']])->assertOk()->assertJsonPath('data.custom_fields.tier', 'plata');
    $api->getJson('/api/accounts?type=organization')->assertOk()->assertJsonCount(1, 'data');
});

it('links custom objects with calculated fields to accounts and filters by them', function () {
    $api = actingInTenant($this->owner, $this->tenant);
    $account = $api->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana'])->json('data.id');

    $api->postJson('/api/custom-objects', [
        'key' => 'pet', 'label' => 'Mascota', 'plural_label' => 'Mascotas',
        'fields' => [
            ['key' => 'name', 'label' => 'Nombre', 'type' => 'text', 'required' => true],
            ['key' => 'species', 'label' => 'Especie', 'type' => 'select', 'options' => ['perro', 'gato']],
            ['key' => 'born_on', 'label' => 'Nacimiento', 'type' => 'date'],
            ['key' => 'age_days', 'label' => 'Edad (días)', 'type' => 'calculated', 'formula' => ['op' => 'days_since', 'field' => 'born_on']],
        ],
    ])->assertCreated();

    $api->postJson('/api/custom-objects', [
        'key' => 'loop', 'label' => 'L', 'plural_label' => 'L',
        'fields' => [
            ['key' => 'a', 'label' => 'A', 'type' => 'calculated', 'formula' => ['op' => 'sum', 'fields' => ['b']]],
            ['key' => 'b', 'label' => 'B', 'type' => 'calculated', 'formula' => ['op' => 'sum', 'fields' => ['a']]],
        ],
    ])->assertUnprocessable();

    $api->postJson('/api/custom-objects/pet/records', ['account_id' => $account, 'data' => ['name' => 'Toby', 'species' => 'perro', 'born_on' => now()->subDays(400)->toDateString()]])
        ->assertCreated()->assertJsonPath('data.age_days', 400);
    $api->postJson('/api/custom-objects/pet/records', ['account_id' => $account, 'data' => ['name' => 'Mia', 'species' => 'gato', 'age_days' => 3]])
        ->assertUnprocessable();
    $api->postJson('/api/custom-objects/pet/records', ['account_id' => $account, 'data' => ['name' => 'Mia', 'species' => 'gato']])->assertCreated();

    $api->getJson('/api/custom-objects/pet/records?field=species&value=perro')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.data.name', 'Toby');
    $api->getJson("/api/accounts/{$account}/overview")->assertOk()->assertJsonPath('linked_objects.0.key', 'pet')->assertJsonCount(2, 'linked_objects.0.records')
        ->assertJsonPath('linked_objects.0.plural_label', 'Mascotas')->assertJsonPath('linked_objects.0.fields.3.label', 'Edad (días)');
});

it('imports accounts from a CSV with column mapping', function () {
    Storage::fake('tenant');
    $api = actingInTenant($this->owner, $this->tenant);
    $api->postJson('/api/field-definitions', ['key' => 'zona_ventas', 'label' => 'Zona de ventas', 'type' => 'text'])->assertCreated();
    $csv = "Nombre,Correo,Telefono,Zona\nAna Pérez,ana@example.com,3001112233,Norte\n,sin-nombre@example.com,,Sur\n";

    $import = $api->post('/api/imports/preview', ['file' => UploadedFile::fake()->createWithContent('clientes.csv', $csv)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data');
    expect($import['headers'])->toBe(['Nombre', 'Correo', 'Telefono', 'Zona']);

    $api->postJson("/api/imports/{$import['id']}/process", ['mapping' => [
        'account' => ['name' => 'Nombre', 'email' => 'Correo', 'phone' => 'Telefono'],
        'contact' => ['first_name' => 'Nombre', 'email' => 'Correo'],
        'custom_fields' => ['zona_ventas' => 'Zona'],
    ]])->assertSuccessful();

    $result = $api->getJson("/api/imports/{$import['id']}")->assertOk()->json('data');
    expect($result['status'])->toBe('completed_with_errors')
        ->and($result['imported_rows'])->toBe(1)
        ->and($result['failed_rows'])->toBe(1);
    $api->getJson('/api/accounts?search=Ana')->assertJsonPath('data.0.custom_fields.zona_ventas', 'Norte');
});

it('exports the tenant data without secrets', function () {
    Storage::fake('tenant');
    $this->tenant->update(['settings' => ['communications' => ['gateway' => ['endpoint' => 'https://relay.test', 'token' => 'super-secret-token', 'webhook_secret' => 'hook-secret']]]]);
    $api = actingInTenant($this->owner, $this->tenant);
    $api->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana'])->assertCreated();

    $export = $api->postJson('/api/exports')->assertSuccessful()->json('data.id');
    $api->getJson("/api/exports/{$export}")->assertOk()->assertJsonPath('data.status', 'completed');
    $download = $api->get("/api/exports/{$export}/download")->assertOk();

    $zipPath = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($zipPath, $download->streamedContent());
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $tenantJson = $zip->getFromName('tenant.json');
    $data = json_decode((string) $zip->getFromName('data.json'), true);
    $zip->close();

    expect($tenantJson)->not->toContain('super-secret-token')->not->toContain('hook-secret')
        ->and(collect($data['accounts'])->pluck('name')->all())->toBe(['Ana']);
});

it('keeps accounts behind permissions', function () {
    $member = memberOf($this->tenant, Permissions::ROLE_MEMBER);
    actingInTenant($member, $this->tenant)->getJson('/api/accounts')->assertOk();
    actingInTenant($member, $this->tenant)->postJson('/api/accounts', ['type' => 'person', 'name' => 'X'])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/custom-objects', ['key' => 'x', 'label' => 'x', 'plural_label' => 'x', 'fields' => [['key' => 'a', 'label' => 'a', 'type' => 'text']]])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/exports')->assertForbidden();
});

it('isolates accounts and custom records between tenants', function () {
    $other = createTenant(['slug' => 'other', 'plan' => 'starter']);
    $otherOwner = ownerOf($other);
    $theirs = actingInTenant($otherOwner, $other)->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ajena'])->json('data.id');

    $api = actingInTenant($this->owner, $this->tenant);
    $api->getJson('/api/accounts')->assertJsonCount(0, 'data');
    $api->getJson("/api/accounts/{$theirs}")->assertNotFound();
    $api->patchJson("/api/accounts/{$theirs}", ['name' => 'Hack'])->assertNotFound();
    $api->postJson("/api/accounts/{$theirs}/contacts", ['first_name' => 'X'])->assertNotFound();
    $api->postJson('/api/accounts/'.$theirs.'/merge', ['duplicate_account_id' => $theirs])->assertNotFound();
});

it('lets the superadmin delete a tenant after confirming its slug', function () {
    Storage::fake('tenant');
    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);
    $this->deleteJson("/api/admin/tenants/{$this->tenant->id}", ['confirm_slug' => 'otro'])->assertUnprocessable();
    $this->deleteJson("/api/admin/tenants/{$this->tenant->id}", ['confirm_slug' => 'acme'])->assertNoContent();
    expect(Tenant::query()->whereKey($this->tenant->id)->exists())->toBeFalse();
});
