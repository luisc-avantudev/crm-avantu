<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Accounts\Models\Order;
use App\Domain\Accounts\Models\OrderItem;
use App\Domain\Accounts\Models\Product;
use App\Domain\Communications\Audience\Addresses;
use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Insights\Models\AccountScore;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth', 'features' => ['mascotas' => true]]);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);

    // A customer with everything; the name says what makes each one different.
    $this->people = asTenant($this->tenant, function () {
        $pets = CustomObjectType::query()->create(['key' => 'mascotas', 'label' => 'Mascota', 'plural_label' => 'Mascotas', 'is_catalog' => false, 'fields' => [
            ['key' => 'nombre', 'label' => 'Nombre', 'type' => 'text'], ['key' => 'especie', 'label' => 'Especie', 'type' => 'text'],
        ]]);
        $dogFood = Product::query()->create(['name' => 'Croquetas perro', 'category' => 'Alimento', 'brand' => 'Chunky', 'attributes' => ['species' => ['PERRO']]]);
        $catFood = Product::query()->create(['name' => 'Arena gato', 'category' => 'Arena', 'brand' => 'Cat Chow', 'attributes' => ['species' => ['GATO']]]);

        $make = function (string $name, array $options = []) use ($pets, $dogFood, $catFood): int {
            $account = Account::query()->create(['type' => 'person', 'name' => $name, 'phone' => $options['account_phone'] ?? null, 'custom_fields' => $options['fields'] ?? []]);
            if ($options['contact'] ?? true) {
                $contact = Contact::query()->create(['account_id' => $account->id, 'first_name' => explode(' ', $name)[0], 'last_name' => 'Prueba', 'is_primary' => true,
                    'phone' => array_key_exists('phone', $options) ? $options['phone'] : '300 111 '.str_pad((string) $account->id, 4, '0', STR_PAD_LEFT),
                    'email' => $options['email'] ?? null]);
                if ($options['consent'] ?? true) {
                    ContactCommunicationPreference::query()->create(['account_id' => $account->id, 'contact_id' => $contact->id, 'channel' => 'whatsapp',
                        'is_allowed' => true, 'consent_status' => 'granted', 'consented_at' => now(), 'consent_source' => 'Tienda', 'legal_basis' => 'Ley 1581']);
                }
            }
            AccountScore::query()->create(['account_id' => $account->id, 'priority' => $options['priority'] ?? 10, 'churn_risk' => $options['churn'] ?? 0,
                'total_orders' => $options['orders'] ?? 2, 'last_order_at' => $options['last_order'] ?? now()->subDays(10)]);
            if ($product = ['dog' => $dogFood, 'cat' => $catFood][$options['buys'] ?? ''] ?? null) {
                $order = Order::query()->create(['account_id' => $account->id, 'occurred_at' => now()->subDays(20), 'status' => 'completed', 'total' => 100]);
                OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'total' => 100]);
                AccountProductCycle::query()->create(['account_id' => $account->id, 'product_id' => $product->id, 'last_order_at' => now()->subDays(20),
                    'next_estimated_at' => $options['next'] ?? now()->addDays(3)]);
            }
            if (isset($options['pet'])) {
                CustomRecord::query()->create(['object_type_id' => $pets->id, 'account_id' => $account->id, 'data' => ['nombre' => $options['pet'][0], 'especie' => $options['pet'][1], 'etapa_vida' => $options['pet'][2] ?? 'Adulto']]);
            }

            return $account->id;
        };

        return [
            'ana' => $make('Ana completa', ['buys' => 'dog', 'pet' => ['Toby', 'Perro', 'Cachorro'], 'priority' => 90]),
            'beto' => $make('Beto gato', ['buys' => 'cat', 'next' => now()->subDays(4), 'orders' => 1]),
            'carla' => $make('Carla perro por campo', ['fields' => ['especie_principal' => 'Perro y gato'], 'priority' => 50]),
            'dani' => $make('Dani sin consentimiento', ['consent' => false, 'buys' => 'dog']),
            'eva' => $make('Eva sin contacto', ['contact' => false]),
            'fabio' => $make('Fabio sin celular', ['phone' => null]),
            'gina' => $make('Gina celular de la cuenta', ['phone' => null, 'account_phone' => '+57 (310) 555-0101']),
            'hugo' => $make('Hugo fijo', ['phone' => '601 222 3333']),
            'ines' => $make('Ines repetida', ['phone' => '+57 310 555 0101']),
        ];
    });
});

function audience(object $test, array $filters = []): TestResponse
{
    return ($test->api)()->postJson('/api/communications/audience/preview', ['channel' => 'whatsapp', ...$filters]);
}

it('normalizes mobile numbers and emails', function () {
    expect(Addresses::phone('300 123 4567'))->toBe('+573001234567')
        ->and(Addresses::phone('573001234567'))->toBe('+573001234567')
        ->and(Addresses::phone('+57 (300) 123-4567'))->toBe('+573001234567')
        ->and(Addresses::phone('601 222 3333'))->toBeNull()
        ->and(Addresses::phone('+1 415 555 0100'))->toBe('+14155550100')
        ->and(Addresses::phone('12'))->toBeNull()
        ->and(Addresses::email(' Ana@Example.COM '))->toBe('ana@example.com')
        ->and(Addresses::email('ana@'))->toBeNull();
});

it('previews the audience with each exclusion reason and personal values', function () {
    $data = audience($this)->assertOk()->json('data');

    expect($data['matched'])->toBe(9)
        ->and($data['recipients'])->toBe(4)
        ->and($data['excluded'])->toBe(['no_contact' => 1, 'no_consent' => 1, 'no_address' => 1, 'invalid_address' => 1, 'weekly_cap' => 0, 'duplicate' => 1])
        ->and($data['excluded_total'])->toBe(5)
        ->and(collect($data['sample'])->pluck('account_name')->all())->toBe(['Ana completa', 'Beto gato', 'Carla perro por campo', 'Gina celular de la cuenta'])
        ->and($data['sample'][3]['address'])->toBe('+573105550101');

    $ana = $data['sample'][0];
    expect($ana['values'])->toMatchArray(['nombre' => 'Ana', 'apellido' => 'Prueba', 'mascota' => 'Toby', 'mascotas' => 'Toby', 'producto_habitual' => 'Croquetas perro'])
        ->and($ana['values']['proxima_recompra'])->not->toBe('');
});

it('applies quick filters: species from fields, pets and products; repurchase; one purchase', function () {
    $names = fn (array $filters) => collect(audience($this, $filters)->assertOk()->json('data.sample'))->pluck('account_name')->all();

    expect($names(['quick' => ['dog_owners']]))->toBe(['Ana completa', 'Carla perro por campo'])
        ->and($names(['quick' => ['cat_owners']]))->toBe(['Beto gato', 'Carla perro por campo'])
        // Same group: OR.
        ->and($names(['quick' => ['dog_owners', 'cat_owners']]))->toBe(['Ana completa', 'Beto gato', 'Carla perro por campo'])
        // Different groups: AND.
        ->and($names(['quick' => ['dog_owners', 'repurchase_soon']]))->toBe(['Ana completa'])
        ->and($names(['quick' => ['repurchase_overdue']]))->toBe(['Beto gato'])
        ->and($names(['quick' => ['one_purchase']]))->toBe(['Beto gato'])
        ->and($names(['quick' => ['puppies']]))->toBe(['Ana completa'])
        // 20 % of 9 scored accounts, rounded up: the 2 best.
        ->and($names(['quick' => ['top_probability']]))->toBe(['Ana completa', 'Carla perro por campo']);
});

it('applies custom filters and segment rules', function () {
    $names = fn (array $filters) => collect(audience($this, $filters)->assertOk()->json('data.sample'))->pluck('account_name')->all();

    expect($names(['brands' => ['Cat Chow']]))->toBe(['Beto gato'])
        ->and($names(['categories' => ['Alimento']]))->toBe(['Ana completa'])
        ->and($names(['species' => ['gato'], 'repurchase_within_days' => 5]))->toBe([])
        ->and($names(['rules' => ['operator' => 'and', 'conditions' => [['field' => 'score.priority', 'operator' => '>=', 'value' => '80']]]]))->toBe(['Ana completa']);

    audience($this, ['quick' => ['nope']])->assertUnprocessable()->assertJsonValidationErrors('quick.0');
    audience($this, ['rules' => ['operator' => 'and', 'conditions' => [['field' => 'accounts.password', 'operator' => '=', 'value' => 'x']]]])
        ->assertUnprocessable()->assertJsonValidationErrors('rules.conditions.0.field');
});

it('keeps a stable control group out of the recipients', function () {
    $first = audience($this, ['holdout_percent' => 50])->assertOk()->json('data');
    $again = audience($this, ['holdout_percent' => 50])->assertOk()->json('data');

    expect($first['recipients'] + $first['holdout'])->toBe(4)
        ->and($first['holdout'])->toBeGreaterThan(0)
        ->and(collect($again['sample'])->pluck('account_id')->all())->toBe(collect($first['sample'])->pluck('account_id')->all());
});

it('downloads the recipients CSV in the format Bridge imports', function () {
    $response = ($this->api)()->post('/api/communications/audience/csv', ['channel' => 'whatsapp', 'quick' => ['dog_owners']])->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv')
        ->and($response->headers->get('X-Audience-Recipients'))->toBe('2');

    $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", $response->getContent()))));
    expect($rows[0])->toBe(['phone_number', 'nombre', 'apellido', 'cuenta', 'mascota', 'mascotas', 'producto_habitual', 'proxima_recompra', 'ultima_compra'])
        ->and(count($rows))->toBe(3)
        ->and($rows[1][0])->toStartWith('+57300111')
        ->and($rows[1][4])->toBe('Toby');

    // Members can preview but not download personal data.
    actingInTenant(memberOf($this->tenant), $this->tenant)->post('/api/communications/audience/csv', ['channel' => 'whatsapp'])->assertForbidden();
});

it('never mixes in accounts from another company', function () {
    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    asTenant($other, function () {
        $account = Account::query()->create(['type' => 'person', 'name' => 'Ajena']);
        $contact = Contact::query()->create(['account_id' => $account->id, 'first_name' => 'Ajena', 'phone' => '3009998877', 'is_primary' => true]);
        ContactCommunicationPreference::query()->create(['account_id' => $account->id, 'contact_id' => $contact->id, 'channel' => 'whatsapp',
            'is_allowed' => true, 'consent_status' => 'granted', 'consented_at' => now(), 'consent_source' => 'Tienda', 'legal_basis' => 'Ley 1581']);
    });

    $data = audience($this)->assertOk()->json('data');
    expect($data['matched'])->toBe(9)->and(collect($data['sample'])->pluck('account_name'))->not->toContain('Ajena');
    expect(($this->api)()->getJson('/api/communications/audience/options')->assertOk()->json('data.species'))->toBe(['Gato', 'Perro']);
});

it('leaves out the pets filters and the mascota column without the mascotas module', function () {
    $this->tenant->update(['features' => null]);
    $names = fn (array $filters): array => collect(audience($this, $filters)->assertOk()->json('data.sample'))->pluck('account_name')->sort()->values()->all();
    $all = $names([]);

    $options = ($this->api)()->getJson('/api/communications/audience/options')->assertOk()->json('data');
    expect($options['pets'])->toBeFalse()
        ->and($options['species'])->toBe([])
        ->and($options['life_stages'])->toBe([])
        ->and(collect($options['quick'])->pluck('key')->all())->not->toContain('dog_owners', 'cat_owners', 'puppies', 'seniors')
        ->and(collect($options['columns'])->pluck('key')->all())->not->toContain('mascota');

    // Species, life stage and pet chips are ignored instead of filtering everyone out.
    expect($names(['quick' => ['dog_owners'], 'species' => ['Perro'], 'life_stages' => ['Cachorro']]))->toBe($all);

    $ana = collect(audience($this)->json('data.sample'))->firstWhere('account_name', 'Ana completa');
    expect($ana['values'])->not->toHaveKey('mascota');

    $csv = ($this->api)()->post('/api/communications/audience/csv', ['channel' => 'whatsapp'])->assertOk()->getContent();
    expect(str_getcsv(explode("\n", (string) $csv)[0], escape: ''))
        ->toBe(['phone_number', 'nombre', 'apellido', 'cuenta', 'producto_habitual', 'proxima_recompra', 'ultima_compra']);
});

it('writes all the pet names as a Spanish list for {{mascotas}}', function () {
    expect(AudienceValues::names([]))->toBe('')
        ->and(AudienceValues::names(['Luna']))->toBe('Luna')
        ->and(AudienceValues::names(['Luna', ' Max ']))->toBe('Luna y Max')
        ->and(AudienceValues::names(['Luna', 'Max', '', 'Luna', 'Toby']))->toBe('Luna, Max y Toby');
});
