<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Templates\TemplateRenderer;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Forms\Models\DataFormLink;

beforeEach(function () {
    config(['app.tenant_front_url' => 'https://{tenant}.rayo.test']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);

    [$this->pets, $this->account, $this->other] = asTenant($this->tenant, function () {
        $type = CustomObjectType::query()->create(['key' => 'mascotas', 'label' => 'Mascota', 'plural_label' => 'Mascotas', 'is_catalog' => false, 'fields' => [
            ['key' => 'nombre', 'label' => 'Nombre', 'type' => 'text', 'required' => true],
            ['key' => 'especie', 'label' => 'Especie', 'type' => 'select', 'required' => true, 'options' => ['Perro', 'Gato']],
            ['key' => 'raza', 'label' => 'Raza', 'type' => 'text'],
            ['key' => 'fecha_nacimiento', 'label' => 'Fecha de nacimiento', 'type' => 'date'],
            ['key' => 'edad_dias', 'label' => 'Edad (días)', 'type' => 'calculated', 'formula' => ['op' => 'days_since', 'field' => 'fecha_nacimiento']],
            ['key' => 'necesidades', 'label' => 'Necesidades', 'type' => 'text'],
        ]]);
        $account = Account::query()->create(['type' => 'person', 'name' => 'Luisa Pérez', 'document_number' => '1.020.304.567', 'phone' => '+57 300 111 2233']);
        Contact::query()->create(['account_id' => $account->id, 'first_name' => 'Luisa', 'is_primary' => true]);
        $other = Account::query()->create(['type' => 'person', 'name' => 'Otro Cliente', 'document_number' => '99887766']);
        CustomRecord::query()->create(['object_type_id' => $type->id, 'account_id' => $other->id, 'data' => ['nombre' => 'Rex', 'especie' => 'Perro']]);

        return [$type->id, $account->id, $other->id];
    });

    $this->payload = [
        'name' => 'Registro de mascotas', 'title' => 'Cuéntanos de tus mascotas', 'intro' => 'Así te recordamos su alimento a tiempo.',
        'thanks' => '¡Gracias! Ya quedaron registradas.', 'account_fields' => ['email'], 'object_type_id' => $this->pets,
        'object_fields' => ['raza', 'fecha_nacimiento'], 'allow_multiple' => true, 'verification' => 'document_last4', 'link_days' => 15,
    ];
    $this->createForm = fn () => ($this->api)()->postJson('/api/data-forms', $this->payload)->assertCreated()->json('data');
    $this->linkFor = function (int $formId, int $accountId): string {
        $url = ($this->api)()->postJson("/api/data-forms/{$formId}/links", ['account_id' => $accountId])->assertOk()->json('data.url');

        return substr($url, strrpos($url, '/') + 1);
    };
    $this->public = fn (string $token, string $path = '') => '/api/forms/data/pets/'.$token.$path;
});

it('designs a form: what to ask, the check and the variable that carries each link', function () {
    ($this->api)()->getJson('/api/data-forms/options')->assertOk()
        ->assertJsonPath('data.objects.0.key', 'mascotas')
        // Calculated fields are never asked: they are worked out.
        ->assertJsonMissing(['key' => 'edad_dias'])
        ->assertJsonPath('data.verifications.0.key', 'document_last4');

    $form = ($this->createForm)();
    expect($form['key'])->toBe('registro_de_mascotas')
        ->and($form['variable'])->toBe('{{ form.registro_de_mascotas.link }}')
        ->and($form['object_label'])->toBe('Mascotas');

    ($this->api)()->postJson('/api/data-forms', [...$this->payload, 'object_fields' => ['edad_dias']])->assertUnprocessable()->assertJsonValidationErrors('object_fields');
    ($this->api)()->postJson('/api/data-forms', [...$this->payload, 'object_type_id' => null, 'account_fields' => []])->assertUnprocessable()->assertJsonValidationErrors('account_fields');
    ($this->api)()->putJson("/api/data-forms/{$form['id']}", [...$this->payload, 'link_days' => 30, 'is_active' => false])->assertOk()
        ->assertJsonPath('data.link_days', 30)->assertJsonPath('data.is_active', false);
    // Members can see forms but not change them.
    actingInTenant(memberOf($this->tenant), $this->tenant)->postJson('/api/data-forms', $this->payload)->assertForbidden();
});

it('identifies the customer by the link and shows nothing before the check', function () {
    $form = ($this->createForm)();
    $token = ($this->linkFor)($form['id'], $this->account);
    expect(strlen($token))->toBe(32);
    // The same account gets the same open link again; another account gets its own.
    expect(($this->linkFor)($form['id'], $this->account))->toBe($token)
        ->and(($this->linkFor)($form['id'], $this->other))->not->toBe($token);

    $this->getJson(($this->public)($token))->assertOk()
        ->assertJsonPath('data.state', 'open')
        ->assertJsonPath('data.title', 'Cuéntanos de tus mascotas')
        ->assertJsonPath('data.verification', 'document_last4')
        ->assertJsonMissingPath('data.account_fields')
        ->assertDontSee('Luisa')->assertDontSee('4567');

    // Without the check (or with a made-up session) nothing can be saved.
    $this->postJson(($this->public)($token, '/submit'), ['records' => [['data' => ['nombre' => 'Toby', 'especie' => 'Perro']]]])->assertUnauthorized();
    $this->postJson(($this->public)($token, '/submit'), [], ['X-Form-Session' => 'inventada'])->assertUnauthorized();
    $this->getJson('/api/forms/data/pets/'.str_repeat('a', 32))->assertNotFound();
});

it('saves the pets and the account data the customer fills straight into their account', function () {
    $form = ($this->createForm)();
    $token = ($this->linkFor)($form['id'], $this->account);

    $session = $this->postJson(($this->public)($token, '/verify'), ['code' => '4567'])->assertOk()
        ->assertJsonPath('data.customer', 'Luisa')
        ->assertJsonPath('data.object.records', [])
        // Required object fields are always asked, plus the chosen ones.
        ->assertJsonPath('data.object.fields.*.key', ['nombre', 'especie', 'raza', 'fecha_nacimiento'])
        ->json('data.session');

    $this->postJson(($this->public)($token, '/submit'), [
        'account' => ['email' => 'luisa@example.com'],
        'records' => [
            ['data' => ['nombre' => 'Toby', 'especie' => 'Perro', 'raza' => 'Beagle', 'fecha_nacimiento' => now()->subYears(2)->toDateString(), 'necesidades' => 'no pedido']],
            ['data' => ['nombre' => 'Misha', 'especie' => 'Gato']],
        ],
    ], ['X-Form-Session' => $session])->assertOk()
        ->assertJsonPath('data.created', 2)
        ->assertJsonPath('data.message', '¡Gracias! Ya quedaron registradas.');

    asTenant($this->tenant, function () {
        $pets = CustomRecord::query()->where('account_id', $this->account)->orderBy('id')->get();
        expect($pets->pluck('data.nombre')->all())->toBe(['Toby', 'Misha'])
            // Fields the form does not ask for are ignored; calculated ones are worked out.
            ->and($pets->first()->data)->not->toHaveKey('necesidades')
            ->and($pets->first()->data['edad_dias'])->toBeGreaterThan(700)
            ->and(Account::query()->find($this->account)->email)->toBe('luisa@example.com')
            ->and(AccountActivity::query()->where('account_id', $this->account)->where('type', 'form')->value('title'))->toBe('Formulario respondido: Registro de mascotas');
    });

    // Back on the link, the customer corrects their own pet; another account's pet is off limits.
    $again = $this->postJson(($this->public)($token, '/verify'), ['code' => '4567'])->assertOk()
        ->assertJsonCount(2, 'data.object.records')->json();
    $toby = $again['data']['object']['records'][0]['id'];
    $foreign = asTenant($this->tenant, fn () => CustomRecord::query()->where('account_id', $this->other)->value('id'));
    $headers = ['X-Form-Session' => $again['data']['session']];
    $this->postJson(($this->public)($token, '/submit'), ['records' => [['id' => $foreign, 'data' => ['nombre' => 'Robado', 'especie' => 'Gato']]]], $headers)
        ->assertUnprocessable();
    $this->postJson(($this->public)($token, '/submit'), ['records' => [['id' => $toby, 'data' => ['nombre' => 'Toby', 'especie' => 'Perro', 'raza' => 'Basset']]]], $headers)
        ->assertOk()->assertJsonPath('data.updated', 1);
    asTenant($this->tenant, fn () => expect(CustomRecord::query()->find($foreign)->data['nombre'])->toBe('Rex')
        ->and(CustomRecord::query()->find($toby)->data['raza'])->toBe('Basset'));

    ($this->api)()->getJson("/api/data-forms/{$form['id']}/links?status=submitted")->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.account_name', 'Luisa Pérez')->assertJsonPath('data.0.submissions', 2);
    ($this->api)()->getJson("/api/data-forms/{$form['id']}")->assertJsonPath('data.stats.submitted', 1);
});

it('validates the answers like the object does', function () {
    $form = ($this->createForm)();
    $token = ($this->linkFor)($form['id'], $this->account);
    $session = $this->postJson(($this->public)($token, '/verify'), ['code' => '4567'])->json('data.session');

    $this->postJson(($this->public)($token, '/submit'), ['records' => [['data' => ['nombre' => '', 'especie' => 'Dragón']]], 'account' => ['email' => 'no-es-correo']], ['X-Form-Session' => $session])
        ->assertUnprocessable()->assertJsonValidationErrors(['records.0.data.nombre', 'records.0.data.especie', 'account.email']);
});

it('locks the link after five wrong checks and refuses expired or turned-off links', function () {
    $form = ($this->createForm)();
    $token = ($this->linkFor)($form['id'], $this->account);
    foreach (range(1, 4) as $try) {
        $this->postJson(($this->public)($token, '/verify'), ['code' => '0000'])->assertUnprocessable()->assertJsonPath('attempts_left', 5 - $try);
    }
    $this->postJson(($this->public)($token, '/verify'), ['code' => '0000'])->assertUnprocessable()->assertJsonPath('attempts_left', 0);
    $this->postJson(($this->public)($token, '/verify'), ['code' => '4567'])->assertStatus(410);
    $this->getJson(($this->public)($token))->assertOk()->assertJsonPath('data.state', 'locked');
    // A locked link is replaced by a new one for the same account.
    expect(($this->linkFor)($form['id'], $this->account))->not->toBe($token);

    $expired = ($this->linkFor)($form['id'], $this->other);
    asTenant($this->tenant, fn () => DataFormLink::query()->where('token', $expired)->update(['expires_at' => now()->subMinute()]));
    $this->getJson(($this->public)($expired))->assertJsonPath('data.state', 'expired');
    $this->postJson(($this->public)($expired, '/verify'), ['code' => '7766'])->assertStatus(410);

    $fresh = ($this->linkFor)($form['id'], $this->other);
    $linkId = asTenant($this->tenant, fn () => DataFormLink::query()->where('token', $fresh)->value('id'));
    ($this->api)()->postJson("/api/data-forms/{$form['id']}/links/{$linkId}/revoke")->assertOk()->assertJsonPath('data.state', 'revoked');
    $this->postJson(($this->public)($fresh, '/verify'), ['code' => '7766'])->assertStatus(410);
});

it('asks the phone digits when the account has no document, and nothing when it has neither', function () {
    $form = ($this->createForm)();
    $noDocument = asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Sin Doc', 'phone' => '3009998877'])->id);
    $nothing = asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Sin Nada'])->id);

    $token = ($this->linkFor)($form['id'], $noDocument);
    $this->getJson(($this->public)($token))->assertJsonPath('data.verification', 'phone_last4');
    $this->postJson(($this->public)($token, '/verify'), ['code' => '8877'])->assertOk();

    $token = ($this->linkFor)($form['id'], $nothing);
    $this->getJson(($this->public)($token))->assertJsonPath('data.verification', 'none');
    $this->postJson(($this->public)($token, '/verify'), [])->assertOk()->assertJsonStructure(['data' => ['session']]);
});

it('puts each customer their own link in journey messages', function () {
    $form = ($this->createForm)();
    ($this->api)()->getJson('/api/communications/variables')->assertOk()->assertSee('form.registro_de_mascotas.link');

    $values = asTenant($this->tenant, function () {
        $message = CommunicationMessage::query()->create([
            'account_id' => $this->account, 'channel' => 'whatsapp', 'status' => 'pending', 'dedupe_key' => 'form:1', 'scheduled_at' => now(), 'metadata' => [],
        ]);

        return app(TemplateRenderer::class)->valuesFor($message, ['Hola, registra a tus mascotas: {{ form.registro_de_mascotas.link }}']);
    });
    $link = asTenant($this->tenant, fn () => DataFormLink::query()->where('account_id', $this->account)->firstOrFail());
    expect($values['form.registro_de_mascotas.link'])->toBe('https://pets.rayo.test/f/'.$link->token)
        ->and($link->source)->toBe('journey');
});

it('keeps forms and links inside their company', function () {
    $form = ($this->createForm)();
    $token = ($this->linkFor)($form['id'], $this->account);
    $intruder = createTenant(['slug' => 'otra']);
    $api = fn () => actingInTenant(ownerOf($intruder), $intruder);

    $api()->getJson('/api/data-forms')->assertOk()->assertJsonCount(0, 'data');
    $api()->getJson("/api/data-forms/{$form['id']}")->assertNotFound();
    $api()->getJson("/api/data-forms/{$form['id']}/links")->assertNotFound();
    $api()->postJson("/api/data-forms/{$form['id']}/links", ['account_id' => $this->account])->assertNotFound();
    // A link only opens under its own company.
    $this->getJson('/api/forms/data/otra/'.$token)->assertNotFound();
    expect(asTenant($intruder, fn () => DataForm::query()->count()))->toBe(0);
});
