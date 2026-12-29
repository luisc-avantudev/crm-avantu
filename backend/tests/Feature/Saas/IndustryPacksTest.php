<?php

use App\Domain\Accounts\Actions\RecalculateCustomRecords;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\IndustryPacks\Actions\ApplyIndustryPack;
use App\Domain\IndustryPacks\IndustryPacks;
use App\Domain\Insights\Models\Segment;
use App\Domain\Repurchase\Models\CrossSellRule;
use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

it('ships the four initial packs in a valid format', function () {
    expect(app(IndustryPacks::class)->keys())->toBe(['distribucion-b2b', 'retail-general', 'retail-mascotas', 'servicios-b2b']);
});

it('applies every pack cleanly to a tenant of its recommended plan', function (string $key) {
    $pack = app(IndustryPacks::class)->find($key);
    $tenant = createTenant(['plan' => $pack['recommended_plan']]);

    $created = app(ApplyIndustryPack::class)->handle($tenant, $key);

    expect($tenant->refresh()->industry_pack)->toBe($key)
        ->and($created['account_fields'])->toBe(count($pack['account_fields'] ?? []))
        ->and($created['segments'])->toBe(count($pack['segments'] ?? []))
        ->and($created['journeys'])->toBe(count($pack['journeys'] ?? []))
        ->and($created['pipelines'])->toBe(count($pack['pipelines'] ?? []));

    // The tenant's own screens read what the pack created.
    $owner = ownerOf($tenant);
    actingInTenant($owner, $tenant)->getJson('/api/field-definitions')->assertOk()->assertJsonCount(count($pack['account_fields'] ?? []), 'data');
    actingInTenant($owner, $tenant)->getJson('/api/custom-objects')->assertOk()->assertJsonCount(count($pack['custom_objects'] ?? []), 'data');
    if ($tenant->hasModule('b2c')) {
        actingInTenant($owner, $tenant)->getJson('/api/segments')->assertOk()->assertJsonCount(count($pack['segments'] ?? []), 'data');
        foreach (asTenant($tenant, fn () => Segment::query()->pluck('id')->all()) as $segmentId) {
            actingInTenant($owner, $tenant)->postJson("/api/segments/{$segmentId}/evaluate")->assertOk();
        }
        foreach (asTenant($tenant, fn () => CommunicationJourney::query()->pluck('id')->all()) as $journeyId) {
            actingInTenant($owner, $tenant)->postJson("/api/communications/journeys/{$journeyId}/preview")->assertOk();
        }
    }
    if ($tenant->hasModule('b2b')) {
        actingInTenant($owner, $tenant)->getJson('/api/sales/pipelines')->assertOk();
        actingInTenant($owner, $tenant)->getJson('/api/sales/settings')->assertOk();
    }
})->with(['retail-mascotas', 'retail-general', 'distribucion-b2b', 'servicios-b2b']);

it('creates the pet pack objects, paused journeys and settings', function () {
    $tenant = createTenant(['plan' => 'growth']);
    app(ApplyIndustryPack::class)->handle($tenant, 'retail-mascotas');

    asTenant($tenant, function (Tenant $tenant) {
        $pets = CustomObjectType::query()->where('key', 'mascotas')->firstOrFail();
        expect(collect($pets->fields)->pluck('key')->all())->toContain('especie', 'raza', 'tamano', 'fecha_nacimiento', 'edad_dias', 'etapa_vida')
            ->and(CommunicationJourney::query()->where('is_active', true)->count())->toBe(0)
            ->and(CommunicationJourney::query()->where('key', 'recuperacion-riesgo')->firstOrFail()->settings['segment_id'])
            ->toBe(Segment::query()->where('key', 'riesgo-abandono')->value('id'))
            ->and(CrossSellRule::query()->count())->toBe(2)
            ->and($tenant->refresh()->settings['commercial_inbox']['default_channel'])->toBe('whatsapp')
            ->and($tenant->settings['purchase_cycles'])->toBe(['minimum_days' => 10, 'categories' => []]);
    });
});

it('turns on the mascotas module with the pet pack, unless it was turned off on purpose', function () {
    $tenant = createTenant(['plan' => 'growth']);
    expect($tenant->hasModule('mascotas'))->toBeFalse();
    app(ApplyIndustryPack::class)->handle($tenant, 'retail-mascotas');
    expect($tenant->fresh()?->hasModule('mascotas'))->toBeTrue();

    $off = createTenant(['plan' => 'growth', 'features' => ['mascotas' => false]]);
    app(ApplyIndustryPack::class)->handle($off, 'retail-mascotas');
    expect($off->fresh()?->hasModule('mascotas'))->toBeFalse();

    $general = createTenant(['plan' => 'growth']);
    app(ApplyIndustryPack::class)->handle($general, 'retail-general');
    expect($general->fresh()?->hasModule('mascotas'))->toBeFalse();
});

it('calculates the pet life stage and brings older pet objects up to date', function () {
    $tenant = createTenant(['plan' => 'growth']);
    asTenant($tenant, function () {
        // The pet object as an earlier pack version created it: life stage typed by hand, no needs field.
        $type = CustomObjectType::query()->create(['key' => 'mascotas', 'label' => 'Mascota', 'plural_label' => 'Mascotas', 'fields' => [
            ['key' => 'nombre', 'label' => 'Nombre', 'type' => 'text', 'required' => true],
            ['key' => 'especie', 'label' => 'Especie', 'type' => 'select', 'options' => ['Perro', 'Gato']],
            ['key' => 'fecha_nacimiento', 'label' => 'Fecha de nacimiento', 'type' => 'date'],
            ['key' => 'etapa_vida', 'label' => 'Etapa de vida', 'type' => 'select', 'options' => ['Cachorro', 'Joven', 'Adulto', 'Senior']],
            ['key' => 'mi_campo', 'label' => 'Campo propio', 'type' => 'text'],
        ]]);
        $type->records()->create(['data' => ['nombre' => 'Toby', 'especie' => 'Perro', 'fecha_nacimiento' => now()->subYears(8)->toDateString(), 'etapa_vida' => 'Joven']]);
        $type->records()->create(['data' => ['nombre' => 'Mia', 'especie' => 'Gato', 'fecha_nacimiento' => now()->subYears(8)->toDateString()]]);
        $type->records()->create(['data' => ['nombre' => 'Rocky', 'especie' => 'Perro', 'fecha_nacimiento' => now()->subMonths(5)->toDateString()]]);
    });

    app(ApplyIndustryPack::class)->handle($tenant, 'retail-mascotas');

    asTenant($tenant, function () {
        $type = CustomObjectType::query()->where('key', 'mascotas')->firstOrFail();
        $fields = collect($type->fields)->keyBy('key');
        $stages = $type->records()->get()->mapWithKeys(fn ($record) => [$record->data['nombre'] => $record->data['etapa_vida'] ?? null])->all();
        // Eight years: senior for a dog, still adult for a cat.
        expect($fields['etapa_vida']['type'])->toBe('calculated')
            ->and($fields->has('necesidades'))->toBeTrue()
            ->and($fields->has('mi_campo'))->toBeTrue()
            ->and($stages)->toBe(['Toby' => 'Senior', 'Mia' => 'Adulto', 'Rocky' => 'Cachorro']);

        // A year later the nightly job moves the puppy on, without touching the audit log.
        $this->travel(1)->years();
        expect(app(RecalculateCustomRecords::class)->handle())->toBeGreaterThan(0)
            ->and($type->records()->get()->firstWhere('data.nombre', 'Rocky')->data['etapa_vida'])->toBe('Adulto');
    });
});

it('only adds what is missing and never overwrites the tenant changes', function () {
    $tenant = createTenant(['plan' => 'enterprise']);
    asTenant($tenant, function () {
        FieldDefinition::query()->create(['entity_type' => 'account', 'key' => 'canal', 'label' => 'Mi canal', 'type' => 'text']);
    });
    $tenant->settings = ['sales' => ['quote_prefix' => 'MIO-']];
    $tenant->save();

    $first = app(ApplyIndustryPack::class)->handle($tenant, 'distribucion-b2b');
    $second = app(ApplyIndustryPack::class)->handle($tenant->refresh(), 'distribucion-b2b');

    expect($first['account_fields'])->toBe(3)
        ->and(array_sum($second))->toBe(0);
    asTenant($tenant, function (Tenant $tenant) {
        expect(FieldDefinition::query()->where('key', 'canal')->value('label'))->toBe('Mi canal')
            ->and(SalesPipeline::query()->where('is_default', true)->value('name'))->toBe('Distribución')
            ->and($tenant->refresh()->settings['sales']['quote_prefix'])->toBe('MIO-');
    });
});

it('refuses a pack whose modules the plan does not include', function () {
    $tenant = createTenant(['plan' => 'starter']);

    expect(fn () => app(ApplyIndustryPack::class)->handle($tenant, 'retail-mascotas'))
        ->toThrow(ValidationException::class);
    expect($tenant->refresh()->industry_pack)->toBeNull();
});

it('lets the superadmin create a tenant with a pack and apply packs later', function () {
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->getJson('/api/admin/industry-packs')->assertOk()->assertJsonCount(4, 'data')
        ->assertJsonPath('data.2.key', 'retail-mascotas');

    $this->postJson('/api/admin/tenants', [
        'slug' => 'mascotas-felices', 'name' => 'Mascotas Felices', 'plan' => 'growth', 'status' => 'trial',
        'industry_pack' => 'retail-mascotas', 'owner_email' => 'duena@felices.test', 'owner_name' => 'Dueña', 'owner_password' => 'una-clave-segura-123',
    ])->assertCreated()
        ->assertJsonPath('data.industry_pack', 'retail-mascotas')
        ->assertJsonPath('data.subscription.status', 'trialing');

    $tenant = Tenant::query()->where('slug', 'mascotas-felices')->firstOrFail();
    expect(asTenant($tenant, fn () => CommunicationTemplate::query()->count()))->toBe(3);

    // A pack the plan cannot run rolls the whole creation back.
    $this->postJson('/api/admin/tenants', [
        'slug' => 'otra', 'name' => 'Otra', 'plan' => 'starter', 'industry_pack' => 'servicios-b2b', 'owner_email' => 'duena@felices.test',
    ])->assertUnprocessable()->assertJsonValidationErrors('industry_pack');
    expect(Tenant::query()->where('slug', 'otra')->exists())->toBeFalse();

    $b2b = createTenant(['plan' => 'enterprise']);
    $this->postJson("/api/admin/tenants/{$b2b->id}/industry-pack", ['industry_pack' => 'servicios-b2b'])
        ->assertOk()->assertJsonPath('data.industry_pack', 'servicios-b2b')->assertJsonPath('created.pipelines', 1);
});
