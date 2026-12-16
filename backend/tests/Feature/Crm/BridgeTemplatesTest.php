<?php

use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;

const BRIDGE_API = 'https://bridge.avantu.tech/api/v1';

beforeEach(function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->meta = [
        'id' => '1234567890', 'name' => 'recompra_croquetas', 'language' => 'es_CO', 'category' => 'MARKETING', 'status' => 'APPROVED',
        'components' => [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hola {{nombre}}'],
            ['type' => 'BODY', 'text' => 'A {{mascota}} se le acaba el alimento. ¿Te lo enviamos?', 'example' => ['body_text_named_params' => [['param_name' => 'mascota', 'example' => 'Toby']]]],
            ['type' => 'FOOTER', 'text' => 'Holanda Pets'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí, enviar'], ['type' => 'URL', 'text' => 'Ver tienda', 'url' => 'https://holanda.example/tienda']]],
        ],
    ];
    $this->positional = [
        'id' => '1149313958096204', 'name' => 'presentacion_avantu', 'language' => 'es_CO', 'status' => 'APPROVED', 'category' => 'MARKETING',
        'components' => [['text' => 'Hola, somos Avantu. ¿Te gustaría ver una demo?', 'type' => 'BODY']],
        'options' => ['parameter_format' => 'POSITIONAL'], 'rejected_reason' => 'NONE', 'synced_at' => '2026-12-15T13:39:05.058Z',
    ];
    Http::fake([
        BRIDGE_API.'/numbers' => Http::response(['items' => [['phone_number_id' => '1098765']]]),
        BRIDGE_API.'/meta-management-jobs/*' => Http::response(['item' => ['id' => '6f1d2c3b-0000-4000-8000-000000000001', 'status' => 'succeeded', 'result' => ['id' => '1234567890']]]),
        BRIDGE_API.'/templates/sample' => Http::response(['handle' => '4::aW1hZ2U=']),
        BRIDGE_API.'/templates/*' => fn (HttpRequest $request) => $request->method() === 'GET'
            ? Http::response(['item' => $this->meta])
            : Http::response(['item' => ['id' => '6f1d2c3b-0000-4000-8000-000000000002', 'status' => 'queued']], 202),
        BRIDGE_API.'/templates*' => fn (HttpRequest $request) => $request->method() === 'POST'
            ? Http::response(['item' => ['id' => '6f1d2c3b-0000-4000-8000-000000000003', 'status' => 'queued']], 202)
            // Shape seen on the Bridge sandbox (2026-12-16).
            : Http::response(['items' => [$this->meta, $this->positional], 'cursor' => null, 'next' => null, 'total' => 2, 'page' => 1, 'pages' => 1, 'per_page' => 100, 'sync' => null]),
    ]);
    Sanctum::actingAs(User::factory()->superadmin()->create());
    $this->putJson("/api/admin/tenants/{$this->tenant->id}/bridge", ['api_key' => 'ah_live_good_key_1234'])->assertOk();
    $this->form = [
        'phone_number_id' => '1098765', 'name' => 'recompra_croquetas', 'language' => 'es_CO', 'category' => 'MARKETING',
        'header' => ['format' => 'TEXT', 'text' => 'Hola {{nombre}}'],
        'body' => 'A {{mascota}} se le acaba el alimento. ¿Te lo enviamos?',
        'footer' => 'Holanda Pets',
        'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí, enviar'], ['type' => 'URL', 'text' => 'Ver tienda', 'value' => 'https://holanda.example/tienda']],
        'examples' => ['nombre' => 'Ana', 'mascota' => 'Toby'],
    ];
});

it('lists the templates of a line flattened for the screen', function () {
    ($this->api)()->getJson('/api/communications/bridge/templates?phone_number_id=1098765')->assertOk()
        ->assertJsonPath('data.0.name', 'recompra_croquetas')
        ->assertJsonPath('data.0.status', 'APPROVED')
        ->assertJsonPath('data.0.header', ['format' => 'TEXT', 'text' => 'Hola {{nombre}}'])
        ->assertJsonPath('data.0.footer', 'Holanda Pets')
        ->assertJsonPath('data.0.buttons.1', ['type' => 'URL', 'text' => 'Ver tienda', 'value' => 'https://holanda.example/tienda'])
        ->assertJsonPath('data.0.variables', ['nombre', 'mascota'])
        ->assertJsonPath('data.0.examples.mascota', 'Toby');
    ($this->api)()->getJson('/api/communications/bridge/templates?phone_number_id=1098765')
        ->assertJsonPath('data.1.rejected_reason', null)
        ->assertJsonPath('data.1.body', 'Hola, somos Avantu. ¿Te gustaría ver una demo?')
        ->assertJsonPath('meta.has_more', false);
    Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), BRIDGE_API.'/templates?')
        && $request['phone_number_id'] === '1098765' && $request['refresh'] === 'false');

    ($this->api)()->getJson('/api/communications/bridge/templates')->assertUnprocessable()->assertJsonValidationErrors('phone_number_id');
    ($this->api)()->getJson('/api/communications/bridge/templates/1234567890?phone_number_id=1098765')->assertOk()->assertJsonPath('data.id', '1234567890');
});

it('builds Meta components with named variables and their examples', function () {
    ($this->api)()->postJson('/api/communications/bridge/templates', $this->form)->assertStatus(202)
        ->assertJsonPath('data.status', 'queued');

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request->url() === BRIDGE_API.'/templates'
        && $request['phone_number_id'] === '1098765'
        && $request['template'] === [
            'name' => 'recompra_croquetas', 'language' => 'es_CO', 'category' => 'MARKETING', 'parameter_format' => 'NAMED',
            'components' => [
                ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hola {{nombre}}', 'example' => ['header_text_named_params' => [['param_name' => 'nombre', 'example' => 'Ana']]]],
                ['type' => 'BODY', 'text' => 'A {{mascota}} se le acaba el alimento. ¿Te lo enviamos?', 'example' => ['body_text_named_params' => [['param_name' => 'mascota', 'example' => 'Toby']]]],
                ['type' => 'FOOTER', 'text' => 'Holanda Pets'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí, enviar'], ['type' => 'URL', 'text' => 'Ver tienda', 'url' => 'https://holanda.example/tienda']]],
            ],
        ]);

    ($this->api)()->getJson('/api/communications/bridge/jobs/6f1d2c3b-0000-4000-8000-000000000001')->assertOk()
        ->assertJsonPath('data', ['id' => '6f1d2c3b-0000-4000-8000-000000000001', 'status' => 'succeeded', 'error' => null, 'template_id' => '1234567890']);
});

it('rejects templates Meta would reject', function () {
    ($this->api)()->postJson('/api/communications/bridge/templates', [...$this->form, 'name' => 'Recompra Croquetas', 'examples' => ['nombre' => 'Ana']])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    ($this->api)()->postJson('/api/communications/bridge/templates', [...$this->form, 'examples' => ['nombre' => 'Ana']])
        ->assertUnprocessable()->assertJsonValidationErrors('examples.mascota');
    ($this->api)()->postJson('/api/communications/bridge/templates', [...$this->form, 'body' => 'Hola {{1}}'])
        ->assertUnprocessable()->assertJsonValidationErrors('body');
    ($this->api)()->postJson('/api/communications/bridge/templates', [...$this->form, 'buttons' => [['type' => 'URL', 'text' => 'Tienda', 'value' => 'http://x.co']]])
        ->assertUnprocessable()->assertJsonValidationErrors('buttons.0.value');
    ($this->api)()->postJson('/api/communications/bridge/templates', [...$this->form, 'header' => ['format' => 'IMAGE']])
        ->assertUnprocessable()->assertJsonValidationErrors('header.handle');
    Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'POST' && str_contains($request->url(), '/templates'));
});

it('edits keeping name and language, and deletes with explicit confirmation', function () {
    $edit = collect($this->form)->except(['name', 'language'])->all();
    ($this->api)()->patchJson('/api/communications/bridge/templates/1234567890', [...$edit, 'name' => 'otro'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    ($this->api)()->patchJson('/api/communications/bridge/templates/1234567890', $edit)->assertStatus(202);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && ! isset($request['template']['name']) && $request['template']['category'] === 'MARKETING');

    ($this->api)()->deleteJson('/api/communications/bridge/templates/1234567890?phone_number_id=1098765')->assertStatus(202);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE'
        && $request->url() === BRIDGE_API.'/templates/1234567890?phone_number_id=1098765&confirm=true');
});

// A real 1x1 PNG, so the test does not need the GD extension (CI images lack it).
const PNG_1X1 = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";

it('uploads a header sample and returns the handle', function () {
    ($this->api)()->post('/api/communications/bridge/templates/sample', [
        'phone_number_id' => '1098765', 'format' => 'IMAGE', 'file' => UploadedFile::fake()->createWithContent('croquetas.png', PNG_1X1),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.handle', '4::aW1hZ2U=');
    ($this->api)()->post('/api/communications/bridge/templates/sample', [
        'phone_number_id' => '1098765', 'format' => 'IMAGE', 'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
});

it('lets members read but only managers change templates', function () {
    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson('/api/communications/bridge/templates?phone_number_id=1098765')->assertOk();
    actingInTenant($member, $this->tenant)->postJson('/api/communications/bridge/templates', $this->form)->assertForbidden();
    actingInTenant($member, $this->tenant)->deleteJson('/api/communications/bridge/templates/1234567890?phone_number_id=1098765')->assertForbidden();

    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    actingInTenant(ownerOf($other), $other)->getJson('/api/communications/bridge/templates?phone_number_id=1098765')->assertUnprocessable();
});
