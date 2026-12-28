<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Accounts\Models\Order;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Models\CampaignRecipient;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Communications\Models\WhatsAppTemplateVariables;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Forms\Models\DataFormLink;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

const CAMPAIGN_BRIDGE = 'https://bridge.avantu.tech/api/v1';
const CAMPAIGN_ID = '7d1f0c2a-3b4c-4d5e-8f90-1234567890ab';

beforeEach(function () {
    Sleep::fake();
    Storage::fake('local');
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    BridgeSettings::save($this->tenant, new BridgeSettings('ah_live_test_key_9999', now()->toIso8601String()));

    asTenant($this->tenant, function () {
        foreach ([['Ana', '3001110001', true], ['Beto', '3001110002', true], ['Carla', '3001110003', false]] as [$name, $phone, $consent]) {
            $account = Account::query()->create(['type' => 'person', 'name' => $name.' Cliente']);
            $contact = Contact::query()->create(['account_id' => $account->id, 'first_name' => $name, 'phone' => $phone, 'email' => strtolower($name).'@example.com', 'is_primary' => true]);
            if ($consent) {
                foreach (['whatsapp', 'sms', 'email'] as $channel) {
                    ContactCommunicationPreference::query()->create(['account_id' => $account->id, 'contact_id' => $contact->id, 'channel' => $channel,
                        'is_allowed' => true, 'consent_status' => 'granted', 'consented_at' => now(), 'consent_source' => 'Tienda', 'legal_basis' => 'Ley 1581']);
                }
            }
        }
    });

    $this->form = [
        'name' => 'Recompra diciembre', 'channel' => 'whatsapp', 'phone_number_id' => '1098765', 'template_id' => '5551234',
        'template_name' => 'recompra_navidad', 'audience' => ['quick' => []],
    ];
    $this->status = 'draft';
    $this->fields = [['key' => 'phone_number', 'label' => 'Celular', 'kind' => 'contact', 'required' => true], ['key' => 'value:nombre', 'label' => 'nombre', 'kind' => 'variable', 'required' => true]];
});

/** A field of the multipart body the CRM sends to Bridge. */
function multipartField(HttpRequest $request, string $name): ?string
{
    $pattern = '/name="'.preg_quote($name, '/').'"(?:; filename="[^"]*")?\r\n(?:[^\r\n]+\r\n)*\r\n(.*?)\r\n--/s';

    return preg_match($pattern, $request->body(), $match) === 1 ? $match[1] : null;
}

function fakeCampaignBridge(object $test, array $extra = []): void
{
    $test->down ??= false;
    $test->limit ??= 1000;
    $item = fn () => ['id' => CAMPAIGN_ID, 'channel' => 'whatsapp', 'name' => 'Recompra diciembre', 'status' => $test->status, 'recipient_count' => 2, 'sent_count' => $test->status === 'sending' ? 1 : 0, 'failed_count' => 0, 'retry' => $test->retry ?? null];
    Http::fake([
        ...$extra,
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/recipients/import' => function (HttpRequest $request) use ($test) {
            $file = multipartField($request, 'file');
            $headers = str_getcsv(strtok((string) $file, "\n"), escape: '');

            return match (multipartField($request, 'mode')) {
                'inspect' => Http::response(['headers' => $headers, 'fields' => $test->fields, 'suggested_mapping' => [], 'total' => 2, 'revision' => '3']),
                'validate' => Http::response(['total' => 2, 'valid' => 2, 'invalid' => 0, 'imported' => 0, 'errors' => [], 'revision' => '3']),
                'replace' => Http::response(['total' => 2, 'valid' => 2, 'invalid' => 0, 'imported' => 2, 'errors' => [], 'revision' => '4']),
            };
        },
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/recipients' => Http::response(['imported' => 0, 'errors' => []]),
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/preview' => Http::response(['recipients' => 2, 'measured' => 2, 'estimated' => '240.50', 'currency' => 'COP', 'send_enabled' => true, 'revision' => '5']),
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/send' => function () use ($test) {
            $test->status = 'sending';

            return Http::response(['item' => ['id' => CAMPAIGN_ID, 'status' => 'dispatching']]);
        },
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/cancel' => Http::response(['item' => ['id' => CAMPAIGN_ID, 'status' => 'cancelled']]),
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID => fn () => $test->down ? Http::response(['message' => 'down'], 503) : Http::response(['item' => $item()]),
        CAMPAIGN_BRIDGE.'/campaigns?per_page=1' => fn () => $test->limit === 'down' ? Http::response([], 503) : Http::response(['items' => [], 'max_recipients' => $test->limit]),
        CAMPAIGN_BRIDGE.'/campaigns' => fn () => Http::response(['item' => $item()], 201),
    ]);
}

function goLiveForCampaigns(object $test): void
{
    ($test->api)()->putJson('/api/communications/settings', ['enabled' => true, 'test_mode' => false, 'weekly_frequency_cap' => 3])->assertOk();
}

it('creates the draft in Bridge, uploads the recipients and keeps the audience snapshot', function () {
    fakeCampaignBridge($this);

    $response = ($this->api)()->postJson('/api/communications/campaigns', [...$this->form, 'audience' => ['holdout_percent' => 0]])->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.recipient_count', 2)
        ->assertJsonPath('data.excluded_count', 1)
        ->assertJsonPath('data.estimated_cost', '240.5000')
        ->assertJsonPath('preview.send_enabled', true);
    $id = $response->json('data.id');

    Http::assertSent(fn (HttpRequest $request) => $request->url() === CAMPAIGN_BRIDGE.'/campaigns' && $request->method() === 'POST'
        && $request['channel'] === 'whatsapp' && $request['template_id'] === '5551234' && $request['phone_number_id'] === '1098765' && ! isset($request['text']));
    // The address column and the template variable are mapped to the CRM's columns.
    Http::assertSent(fn (HttpRequest $request) => multipartField($request, 'mode') === 'replace' && multipartField($request, 'revision') === '3'
        && json_decode((string) multipartField($request, 'mapping'), true) === ['phone_number' => 0, 'value:nombre' => 1]);

    $campaign = asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id));
    expect($campaign->bridge_campaign_id)->toBe(CAMPAIGN_ID)
        ->and($campaign->bridge_revision)->toBe('5')
        ->and(Storage::disk('local')->get((string) $campaign->csv_path))->toContain('+573001110001');
    $snapshot = asTenant($this->tenant, fn () => CampaignRecipient::query()->orderBy('row_number')->get());
    expect($snapshot->pluck('address')->all())->toBe(['+573001110001', '+573001110002'])
        ->and($snapshot->first()->values['nombre'])->toBe('Ana');

    ($this->api)()->getJson("/api/communications/campaigns/{$id}/recipients")->assertOk()->assertJsonPath('meta.total', 2);
    ($this->api)()->getJson('/api/communications/campaigns?channel=whatsapp')->assertOk()->assertJsonPath('data.0.id', $id);
});

it('gives each recipient their own form link in the {{enlace}} column', function () {
    config(['app.tenant_front_url' => 'https://{tenant}.rayo.test']);
    $this->fields[] = ['key' => 'value:enlace', 'label' => 'enlace', 'kind' => 'variable', 'required' => true];
    fakeCampaignBridge($this);
    $form = asTenant($this->tenant, fn () => DataForm::query()->create([
        'key' => 'mascotas', 'name' => 'Mascotas', 'title' => 'Tus mascotas', 'account_fields' => ['email'], 'verification' => 'document_last4', 'link_days' => 15,
    ]));

    $id = ($this->api)()->postJson('/api/communications/campaigns', [...$this->form, 'form_id' => $form->id])->assertCreated()
        ->assertJsonPath('data.form_id', $form->id)->json('data.id');

    Http::assertSent(fn (HttpRequest $request) => multipartField($request, 'mode') === 'replace'
        && json_decode((string) multipartField($request, 'mapping'), true) === ['phone_number' => 0, 'value:nombre' => 1, 'value:enlace' => 7]);
    $links = asTenant($this->tenant, fn () => DataFormLink::query()->orderBy('account_id')->get());
    expect($links)->toHaveCount(2)
        ->and($links->pluck('campaign_id')->unique()->all())->toBe([$id])
        ->and($links[0]->token)->not->toBe($links[1]->token);
    $snapshot = asTenant($this->tenant, fn () => CampaignRecipient::query()->orderBy('row_number')->get());
    expect($snapshot->first()->values['enlace'])->toBe('https://pets.rayo.test/f/'.$links[0]->token);
    $campaign = asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id));
    expect(Storage::disk('local')->get((string) $campaign->csv_path))->toContain('https://pets.rayo.test/f/'.$links[1]->token);

    // Saving again keeps the same personal links.
    ($this->api)()->putJson("/api/communications/campaigns/{$id}", [...$this->form, 'form_id' => $form->id])->assertOk();
    expect(asTenant($this->tenant, fn () => DataFormLink::query()->count()))->toBe(2);

    // {{enlace}} needs a form.
    ($this->api)()->postJson('/api/communications/campaigns', ['name' => 'SMS', 'channel' => 'sms', 'text' => 'Registra tu mascota: {{enlace}}', 'audience' => ['quick' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors('form_id');
});

it('explains which message variables the CRM cannot fill', function () {
    $this->fields[] = ['key' => 'value:codigo_descuento', 'label' => 'codigo_descuento', 'kind' => 'variable', 'required' => true];
    fakeCampaignBridge($this);

    ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertUnprocessable()
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'codigo_descuento'));
});

it('accepts catalog variable names in the message and sends them as the CSV columns', function () {
    fakeCampaignBridge($this);
    $sms = ['name' => 'SMS', 'channel' => 'sms', 'audience' => ['quick' => []]];

    $id = ($this->api)()->postJson('/api/communications/campaigns', [...$sms, 'text' => 'Hola {{ contact.first_name }}, de {{cuenta}}'])->assertCreated()->json('data.id');

    expect(asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id))->text)->toBe('Hola {{nombre}}, de {{cuenta}}');
    Http::assertSent(fn (HttpRequest $request) => $request->url() === CAMPAIGN_BRIDGE.'/campaigns' && $request['text'] === 'Hola {{nombre}}, de {{cuenta}}');

    // A variable that no column fills is refused before anything reaches Bridge.
    ($this->api)()->postJson('/api/communications/campaigns', [...$sms, 'text' => 'Precio {{product.price}} {{codigo}}'])
        ->assertUnprocessable()->assertJsonValidationErrors('text')
        ->assertJsonPath('errors.text.0', fn (string $error) => str_contains($error, 'product.price, codigo'));
    // {{mascota}} only exists with the mascotas module.
    ($this->api)()->postJson('/api/communications/campaigns', [...$sms, 'text' => 'Hola {{mascota}}'])->assertUnprocessable()->assertJsonValidationErrors('text');
});

it('remembers the CRM template an SMS campaign started from, of the same channel only', function () {
    fakeCampaignBridge($this);
    [$sms, $email] = asTenant($this->tenant, fn () => [
        CommunicationTemplate::query()->create(['key' => 'sms', 'name' => 'SMS', 'channel' => 'sms', 'body' => 'Hola {{nombre}}']),
        CommunicationTemplate::query()->create(['key' => 'mail', 'name' => 'Correo', 'channel' => 'email', 'subject' => 'Hola', 'body' => 'Hola']),
    ]);
    $form = ['name' => 'SMS', 'channel' => 'sms', 'text' => 'Hola {{nombre}}', 'audience' => ['quick' => []]];

    $id = ($this->api)()->postJson('/api/communications/campaigns', [...$form, 'message_template_id' => $sms->id])->assertCreated()
        ->assertJsonPath('data.message_template_id', $sms->id)->json('data.id');
    ($this->api)()->postJson('/api/communications/campaigns', [...$form, 'message_template_id' => $email->id])
        ->assertUnprocessable()->assertJsonValidationErrors('message_template_id');
    ($this->api)()->postJson('/api/communications/campaigns', [...$this->form, 'message_template_id' => $sms->id])
        ->assertUnprocessable()->assertJsonValidationErrors('message_template_id');

    // Deleting the template keeps the campaign and its text.
    asTenant($this->tenant, fn () => $sms->delete());
    $campaign = asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id));
    expect($campaign->message_template_id)->toBeNull()->and($campaign->text)->toBe('Hola {{nombre}}');
});

it('fills a WhatsApp variable named otherwise with the CRM variable saved for the template', function () {
    $this->fields[] = ['key' => 'value:cliente', 'label' => 'cliente', 'kind' => 'variable', 'required' => true];
    fakeCampaignBridge($this);
    asTenant($this->tenant, fn () => WhatsAppTemplateVariables::remember(
        ['phone_number_id' => '1098765', 'template_id' => '5551234', 'template_name' => 'recompra_navidad', 'language' => 'es_CO'],
        ['cliente' => 'account.name'],
    ));
    ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertCreated();

    // {{cliente}} goes in the `cuenta` column (the fourth of the file).
    Http::assertSent(fn (HttpRequest $request) => multipartField($request, 'mode') === 'replace'
        && json_decode((string) multipartField($request, 'mapping'), true) === ['phone_number' => 0, 'value:nombre' => 1, 'value:cliente' => 3]);
});

it('refuses an empty audience and does not create anything in Bridge', function () {
    fakeCampaignBridge($this);
    ($this->api)()->postJson('/api/communications/campaigns', [...$this->form, 'audience' => ['quick' => ['one_purchase']]])
        ->assertUnprocessable()->assertJsonValidationErrors('audience');

    Http::assertNothingSent();
    expect(asTenant($this->tenant, fn () => Campaign::query()->count()))->toBe(0);
});

it('takes the recipient limit from Bridge, on the screen and when saving', function () {
    $this->limit = 1;
    fakeCampaignBridge($this);

    ($this->api)()->postJson('/api/communications/audience/preview', ['channel' => 'whatsapp'])->assertOk()
        ->assertJsonPath('data.recipients', 2)->assertJsonPath('data.bridge_limit', 1);
    ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertUnprocessable()
        ->assertJsonPath('errors.audience.0', 'Bridge acepta hasta 1 destinatarios por campaña y la población tiene 2. Ajusta los filtros o divide la campaña.');
    expect(asTenant($this->tenant, fn () => Campaign::query()->count()))->toBe(0);
    // Remembered: Bridge was asked once for both.
    Http::assertSentCount(1);
});

it('uses the default recipient limit, without retrying, when Bridge does not report it', function (mixed $answer) {
    $this->limit = $answer;
    fakeCampaignBridge($this);

    ($this->api)()->postJson('/api/communications/audience/preview', ['channel' => 'whatsapp'])->assertOk()
        ->assertJsonPath('data.bridge_limit', 1000);
    Http::assertSentCount(1);
})->with(['down' => 'down', 'older Bridge' => 0]);

it('validates each channel: SMS up to 160 characters, email needs a sender and a subject', function () {
    $sms = ['name' => 'SMS', 'channel' => 'sms', 'audience' => ['quick' => []]];
    ($this->api)()->postJson('/api/communications/campaigns', [...$sms, 'text' => str_repeat('a', 161)])->assertUnprocessable()->assertJsonValidationErrors('text');
    ($this->api)()->postJson('/api/communications/campaigns', [...$sms, 'text' => 'Hola', 'template_id' => '1'])->assertUnprocessable()->assertJsonValidationErrors('template_id');
    ($this->api)()->postJson('/api/communications/campaigns', ['name' => 'Correo', 'channel' => 'email', 'text' => 'Hola', 'audience' => ['quick' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors(['smtp_profile_id', 'subject']);
    actingInTenant(memberOf($this->tenant), $this->tenant)->postJson('/api/communications/campaigns', $this->form)->assertForbidden();
});

it('never sends in test mode, and sends with the typed name once sending is live', function () {
    fakeCampaignBridge($this);
    $id = ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertCreated()->json('data.id');
    $confirm = ['confirm' => true, 'name' => 'Recompra diciembre'];

    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", $confirm)->assertStatus(409)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'modo de prueba'));
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/send'));

    goLiveForCampaigns($this);
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", [...$confirm, 'name' => 'Otra'])->assertUnprocessable()->assertJsonValidationErrors('name');
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", $confirm)->assertOk()
        ->assertJsonPath('data.status', 'sending')
        ->assertJsonPath('data.sent_count', 1)
        ->assertJsonPath('data.editable', false);
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/send') && $request['confirm'] === true && $request['revision'] === '5' && ! isset($request['budget']));

    // Sent: no more edits.
    ($this->api)()->putJson("/api/communications/campaigns/{$id}", $this->form)->assertStatus(409);
});

it('rewrites a draft: empties the recipients, sends the full draft and uploads the file again', function () {
    fakeCampaignBridge($this);
    $id = ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertCreated()->json('data.id');

    // No control group: with two accounts, which ones a 50 % control group takes depends on their ids,
    // and it can take both, which leaves the campaign without recipients.
    ($this->api)()->putJson("/api/communications/campaigns/{$id}", [...$this->form, 'name' => 'Recompra navidad', 'audience' => ['holdout_percent' => 0]])->assertOk()
        ->assertJsonPath('data.name', 'Recompra navidad');
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/recipients') && $request['items'] === []);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && $request['name'] === 'Recompra navidad');

    $campaign = asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id));
    expect($campaign->recipient_count + $campaign->holdout_count)->toBe(2)
        ->and(asTenant($this->tenant, fn () => CampaignRecipient::query()->count()))->toBe(2);
});

it('shows the local copy with its sync time when Bridge does not answer', function () {
    fakeCampaignBridge($this);
    $id = ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertCreated()->json('data.id');

    $this->down = true;
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk()
        ->assertJsonPath('meta.stale', true)
        ->assertJsonPath('data.name', 'Recompra diciembre')
        ->assertJsonPath('data.last_synced_at', fn (?string $value) => $value !== null);
});

it('keeps campaigns inside their company', function () {
    fakeCampaignBridge($this);
    $id = ($this->api)()->postJson('/api/communications/campaigns', $this->form)->assertCreated()->json('data.id');

    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    actingInTenant(ownerOf($other), $other)->getJson("/api/communications/campaigns/{$id}")->assertNotFound();
    actingInTenant(ownerOf($other), $other)->getJson('/api/communications/campaigns')->assertOk()->assertJsonCount(0, 'data');
});

/** Bridge's per-recipient results: Ana delivered, Beto failed (Bridge writes phones without "+"). */
function recipientResults(object $test): array
{
    $test->results ??= ['delivered', 'failed'];
    $test->providerStatus ??= 'DELIVERED';

    return [CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/recipients?*' => fn () => Http::response(['page' => 1, 'pages' => 1, 'per_page' => 200, 'total' => 2, 'items' => [
        ['id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'row_number' => 1, 'phone_number' => '573001110001', 'status' => $test->results[0], 'provider_status' => $test->providerStatus, 'charged_cost' => '120.25'],
        ['id' => 'aaaaaaaa-0000-4000-8000-000000000002', 'row_number' => 2, 'phone_number' => '573001110002', 'status' => $test->results[1], 'error' => 'Número sin WhatsApp', 'charged_cost' => '0'],
    ]])];
}

function sentCampaign(object $test, array $audience = ['holdout_percent' => 0]): int
{
    fakeCampaignBridge($test, recipientResults($test));
    $id = ($test->api)()->postJson('/api/communications/campaigns', [...$test->form, 'audience' => $audience])->assertCreated()->json('data.id');
    goLiveForCampaigns($test);
    ($test->api)()->postJson("/api/communications/campaigns/{$id}/send", ['confirm' => true, 'name' => 'Recompra diciembre'])->assertOk();

    return $id;
}

it('reads each recipient result from Bridge, writes it on the customer timeline and sums up the delivery', function () {
    $id = sentCampaign($this);

    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk()->assertJsonPath('meta.stale', false);
    $rows = ($this->api)()->getJson("/api/communications/campaigns/{$id}/recipients")->assertOk()->json('data');
    expect(collect($rows)->pluck('status')->all())->toBe(['delivered', 'failed'])
        ->and($rows[0]['status_label'])->toBe('Entregado')
        ->and($rows[1]['error'])->toBe('Número sin WhatsApp');

    $activities = asTenant($this->tenant, fn () => AccountActivity::query()->where('type', 'campaign')->orderBy('id')->get());
    expect($activities)->toHaveCount(2)
        ->and($activities[0]->title)->toBe('Campaña WhatsApp: Recompra diciembre')
        ->and($activities[0]->description)->toContain('Entregado')
        ->and($activities[1]->description)->toContain('Número sin WhatsApp');

    // The account timeline links each campaign activity to its campaign.
    ($this->api)()->getJson("/api/accounts/{$activities[0]->account_id}/activities")->assertOk()
        ->assertJsonPath('data.0.campaign_id', $id);

    // The scheduled sync moves Ana to "read" and updates her activity instead of adding one.
    $this->results = ['read', 'failed'];
    Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);
    $activities = asTenant($this->tenant, fn () => AccountActivity::query()->where('type', 'campaign')->orderBy('id')->get());
    expect($activities)->toHaveCount(2)->and($activities[0]->description)->toContain('Leído');

    ($this->api)()->getJson("/api/communications/campaigns/{$id}/results")->assertOk()
        ->assertJsonPath('data.delivery.delivered', 1)
        ->assertJsonPath('data.delivery.read', 1)
        ->assertJsonPath('data.delivery.read_rate', 1)
        ->assertJsonPath('data.delivery.failed', 1)
        ->assertJsonPath('data.delivery.charged_cost', 120.25)
        ->assertJsonPath('data.conversion.days', 14);
});

it('draws the campaign metrics: funnel, reach, deliveries and reads over time and failure reasons', function () {
    $id = sentCampaign($this);
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk();
    $this->travel(3)->hours();
    $this->results = ['read', 'failed'];
    Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);

    $ana = asTenant($this->tenant, fn () => CampaignRecipient::query()->where('address', '+573001110001')->firstOrFail());
    expect($ana->delivered_at)->not->toBeNull()->and($ana->read_at)->not->toBeNull()
        ->and($ana->read_at->gt($ana->delivered_at))->toBeTrue();

    $metrics = ($this->api)()->getJson("/api/communications/campaigns/{$id}/results")->assertOk()
        ->assertJsonPath('data.metrics.funnel.recipients', 2)
        ->assertJsonPath('data.metrics.funnel.sent', 2)
        ->assertJsonPath('data.metrics.funnel.delivered', 1)
        ->assertJsonPath('data.metrics.funnel.read', 1)
        ->assertJsonPath('data.metrics.funnel.failed', 1)
        ->assertJsonPath('data.metrics.reach.accounts', 2)
        ->assertJsonPath('data.metrics.reach.reached', 1)
        ->assertJsonPath('data.metrics.reach.read', 1)
        ->assertJsonPath('data.metrics.timeline.unit', 'hour')
        ->assertJsonPath('data.metrics.timeline.timezone', 'America/Bogota')
        ->assertJsonPath('data.metrics.failures.0.reason', 'Número sin WhatsApp')
        ->assertJsonPath('data.metrics.failures.0.total', 1)
        ->json('data.metrics.timeline.buckets');
    // One bucket per hour from the send to the read, with the delivery first and the read three hours later.
    expect($metrics)->toHaveCount(4)
        ->and(array_sum(array_column($metrics, 'delivered')))->toBe(1)
        ->and(array_sum(array_column($metrics, 'read')))->toBe(1)
        ->and($metrics[0]['delivered'])->toBe(1)
        ->and($metrics[3]['read'])->toBe(1);
});

it('leaves the metrics empty until the campaign is sent', function () {
    fakeCampaignBridge($this, []);
    $id = ($this->api)()->postJson('/api/communications/campaigns', [...$this->form, 'audience' => ['holdout_percent' => 0]])->assertCreated()->json('data.id');
    ($this->api)()->getJson("/api/communications/campaigns/{$id}/results")->assertOk()->assertJsonPath('data.metrics', null);
});

it('takes the read receipt from provider_status when Bridge keeps its own status as delivered', function () {
    $id = sentCampaign($this);
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk();
    ($this->api)()->getJson("/api/communications/campaigns/{$id}/results")->assertOk()
        ->assertJsonPath('data.delivery.delivered', 1)
        ->assertJsonPath('data.delivery.read', 0)
        ->assertJsonPath('data.delivery.read_rate', 0);

    $this->providerStatus = 'read';
    Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);
    $rows = ($this->api)()->getJson("/api/communications/campaigns/{$id}/recipients")->assertOk()->json('data');
    expect($rows[0]['status'])->toBe('read')->and($rows[0]['status_label'])->toBe('Leído');
    ($this->api)()->getJson("/api/communications/campaigns/{$id}/results")->assertOk()
        ->assertJsonPath('data.delivery.delivered', 1)
        ->assertJsonPath('data.delivery.read', 1);
});

it('compares purchases of recipients with the control group after sending', function () {
    $id = sentCampaign($this);
    // Beto plays the control group: he received nothing.
    asTenant($this->tenant, fn () => CampaignRecipient::query()->where('address', '+573001110002')->update(['is_holdout' => true, 'status' => 'holdout']));
    $ana = asTenant($this->tenant, fn () => CampaignRecipient::query()->where('address', '+573001110001')->value('account_id'));
    $order = fn (string $total, $at) => asTenant($this->tenant, fn () => Order::query()->create(['source' => 'manual', 'account_id' => $ana, 'status' => 'completed',
        'currency' => 'COP', 'occurred_at' => $at, 'subtotal' => $total, 'discount_total' => '0', 'total' => $total]));
    $order('50000', now()->addHour());
    $order('9000', now()->subDays(3)); // before sending: does not count
    $this->travel(2)->hours();

    ($this->api)()->getJson("/api/communications/campaigns/{$id}/results?days=7")->assertOk()
        ->assertJsonPath('data.conversion.recipients.buyers', 1)
        ->assertJsonPath('data.conversion.recipients.revenue', 50000)
        ->assertJsonPath('data.conversion.holdout.accounts', 1)
        ->assertJsonPath('data.conversion.holdout.buyers', 0)
        ->assertJsonPath('data.conversion.lift_points', 100)
        ->assertJsonPath('data.conversion.incremental_revenue', 50000)
        ->assertJsonPath('data.conversion.complete', false);
});

it('registers the Bridge webhook and applies signed recipient events in order', function () {
    $id = sentCampaign($this);
    config(['app.url' => 'http://localhost']);
    ($this->api)()->postJson('/api/communications/bridge/webhook')->assertUnprocessable();

    config(['app.url' => 'https://crm.example.com']);
    fakeCampaignBridge($this, [
        CAMPAIGN_BRIDGE.'/campaign-event-subscriptions' => Http::response(['item' => ['id' => 'bbbbbbbb-0000-4000-8000-000000000001'], 'secret' => 'whsec_test'], 201),
        ...recipientResults($this),
    ]);
    ($this->api)()->postJson('/api/communications/bridge/webhook')->assertOk()
        ->assertJsonPath('data.webhook_configured', true)
        ->assertJsonPath('data.webhook_emails', true)
        ->assertJsonPath('data.webhook_url', 'https://crm.example.com/api/webhooks/bridge/pets')
        ->assertJsonMissingPath('data.webhook_secret');
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/campaign-event-subscriptions')
        && $request['url'] === 'https://crm.example.com/api/webhooks/bridge/pets' && in_array('email.unsubscribed', $request['event_types'], true) && in_array('campaign.status', $request['event_types'], true) && $request['email_scope'] === 'both');

    $post = function (array $event, ?int $timestamp = null, string $secret = 'whsec_test') {
        $body = json_encode($event);
        $timestamp ??= time();

        return $this->call('POST', '/api/webhooks/bridge/pets', [], [], [], [
            'HTTP_X_AVANTU_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_AVANTU_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    };
    $event = fn (string $status) => ['id' => '10', 'type' => 'campaign.recipient.status', 'campaign_id' => CAMPAIGN_ID, 'recipient_id' => null, 'channel' => 'whatsapp',
        'data' => ['phone_number' => '+573001110001', 'status' => $status], 'occurred_at' => now()->toIso8601String(), 'client_id' => 'cccccccc-0000-4000-8000-000000000001'];

    $post($event('read'), secret: 'otro')->assertUnauthorized();
    $post($event('read'), time() - 3600)->assertUnauthorized();
    $post($event('read'))->assertOk()->assertJsonPath('applied', 1);
    // A late "delivered" never takes Ana back from "read".
    $post($event('delivered'))->assertOk()->assertJsonPath('applied', 0);
    $post(['id' => '11', 'type' => 'campaign.status', 'campaign_id' => CAMPAIGN_ID, 'channel' => 'whatsapp', 'data' => ['status' => 'completed', 'sent_count' => 2],
        'occurred_at' => now()->toIso8601String(), 'client_id' => 'cccccccc-0000-4000-8000-000000000001'])->assertOk();

    $campaign = asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id));
    expect($campaign->status)->toBe('completed')->and($campaign->sent_count)->toBe(2)
        ->and(asTenant($this->tenant, fn () => CampaignRecipient::query()->where('address', '+573001110001')->value('status')))->toBe('read');

    // Registering the webhook needs the manage permission; another company's slug does not accept this company's secret.
    $this->call('POST', '/api/webhooks/bridge/otra-empresa', [], [], [], ['HTTP_X_AVANTU_TIMESTAMP' => (string) time(), 'HTTP_X_AVANTU_SIGNATURE' => 'sha256=x'], '{}')->assertNotFound();
    actingInTenant(memberOf($this->tenant), $this->tenant)->postJson('/api/communications/bridge/webhook')->assertForbidden();
});

it('sends an email designed in HTML, with its inline images, as Bridge expects', function () {
    $this->fields = [['key' => 'email', 'label' => 'Correo', 'kind' => 'email', 'required' => true], ['key' => 'value:nombre', 'label' => 'nombre', 'kind' => 'text', 'required' => true]];
    fakeCampaignBridge($this);
    $html = '<h2 style="color:#087582">Hola <strong>{{nombre}}</strong></h2><p><img src="data:image/png;base64,'.base64_encode('png-bytes').'" alt="Logo"></p>';
    $email = ['name' => 'Correo visual', 'channel' => 'email', 'smtp_profile_id' => '10000000-0000-4000-8000-000000000001', 'subject' => 'Hola {{nombre}}',
        'text_format' => 'html', 'html' => $html, 'audience' => ['quick' => []]];

    $id = ($this->api)()->postJson('/api/communications/campaigns', $email)->assertCreated()->json('data.id');
    Http::assertSent(fn (HttpRequest $request) => $request->url() === CAMPAIGN_BRIDGE.'/campaigns' && $request['text_format'] === 'html'
        && $request['html'] === $html && ! isset($request['text']));
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk()->assertJsonPath('data.html', $html)->assertJsonPath('data.text_format', 'html');
    ($this->api)()->getJson('/api/communications/campaigns')->assertOk()->assertJsonMissingPath('data.0.html');

    // HTML needs the html format, and plain text still works without it.
    ($this->api)()->postJson('/api/communications/campaigns', [...$email, 'text_format' => 'html', 'html' => null])->assertUnprocessable()->assertJsonValidationErrors('html');
    ($this->api)()->postJson('/api/communications/campaigns', [...$email, 'channel' => 'sms', 'text' => 'Hola', 'smtp_profile_id' => null, 'subject' => null])
        ->assertUnprocessable()->assertJsonValidationErrors(['text_format', 'html']);
});

it('refuses HTML over Bridge limits: remote images, too many or too heavy images, too much markup', function () {
    $base = ['name' => 'Correo', 'channel' => 'email', 'smtp_profile_id' => '10000000-0000-4000-8000-000000000001', 'subject' => 'Hola',
        'text_format' => 'html', 'audience' => ['quick' => []]];
    $image = fn (int $bytes) => '<img src="data:image/png;base64,'.base64_encode(str_repeat('a', $bytes)).'">';
    $check = fn (string $html, string $needle) => ($this->api)()->postJson('/api/communications/campaigns', [...$base, 'html' => $html])
        ->assertUnprocessable()->assertJsonPath('errors.html', fn (array $errors) => collect($errors)->contains(fn ($error) => str_contains($error, $needle)));

    $check('<p>Hola</p><img src="https://example.com/logo.png">', 'internet');
    $check(str_repeat($image(10), 6), 'máximo es 5');
    $check($image(410 * 1024), 'por imagen');
    $check(str_repeat($image(330 * 1024), 3), '960 KB');
    $check('<p>'.str_repeat('a', 61_000).'</p>', '60 KB');
});

it('asks Bridge to clean the editor HTML without creating anything', function () {
    fakeCampaignBridge($this, [CAMPAIGN_BRIDGE.'/campaigns/email-content/preview' => Http::response([
        'html' => '<p>Hola <img src="cid:abc@campaign.avantu"></p>', 'images' => [['cid' => 'abc@campaign.avantu', 'content_type' => 'image/png', 'data' => 'iVBOR']], 'skipped_images' => 1,
    ])]);

    ($this->api)()->postJson('/api/communications/campaigns/email-content', ['html' => '<p onclick="x()">Hola</p>'])->assertOk()
        ->assertJsonPath('data.html', '<p>Hola <img src="cid:abc@campaign.avantu"></p>')
        ->assertJsonPath('data.images.0.cid', 'abc@campaign.avantu')
        ->assertJsonPath('data.skipped_images', 1)
        ->assertJsonPath('data.problems', []);
    expect(asTenant($this->tenant, fn () => Campaign::query()->count()))->toBe(0);
    actingInTenant(memberOf($this->tenant), $this->tenant)->postJson('/api/communications/campaigns/email-content', ['html' => '<p>x</p>'])->assertForbidden();
});

/** An HTML email campaign already created, with the tracking routes of Bridge faked. */
function trackedCampaign(object $test, array $overrides = []): int
{
    $test->fields = [['key' => 'email', 'label' => 'Correo', 'kind' => 'email', 'required' => true]];
    $test->policy = ['opens' => true, 'clicks' => true, 'window_days' => 30, 'revision' => 7];
    $test->trackingRevision = 7;
    $test->tracking = ['policy' => $test->policy, 'last_sync_at' => '2026-12-24T12:00:00Z', 'provider' => 'smtp', 'tracked_sends' => 2,
        'opens' => 3, 'unique_opens' => 1, 'automated_opens' => 1, 'unknown_opens' => 2,
        'clicks' => 2, 'unique_clicks' => 1, 'automated_clicks' => 1, 'likely_human_clicks' => 1, 'unknown_clicks' => 0, 'unsubscribed' => null, 'spam' => null];
    fakeCampaignBridge($test, [
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/preview*' => fn () => Http::response(['recipients' => 2, 'send_enabled' => true, 'revision' => '5',
            'tracking_revision' => $test->trackingRevision, 'tracking_policy' => $test->policy]),
        CAMPAIGN_BRIDGE.'/email-marketing-exclusions' => fn () => Http::response(['ok' => true], $test->exclusions ?? 200),
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/retry' => fn () => Http::response(['item' => ['id' => CAMPAIGN_ID, 'status' => 'dispatching']], $test->retryAnswer ?? 202),
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/tracking' => fn () => $test->tracking === null
            ? Http::response(['error' => ['message' => 'x']], 404) : Http::response(['item' => $test->tracking]),
        CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/recipients?*' => fn () => Http::response(['page' => 1, 'pages' => 1, 'items' => [
            ['id' => '11111111-1111-4111-8111-111111111111', 'email' => 'ana@example.com', 'status' => 'sent',
                'tracking' => ['opens' => 3, 'clicks' => 2, 'first_open_at' => now()->toIso8601String(), 'last_open_at' => now()->toIso8601String(), 'unsubscribed' => $test->unsubscribed ?? false]],
            ['id' => '22222222-2222-4222-8222-222222222222', 'email' => 'beto@example.com', 'status' => 'sent', 'tracking' => null],
        ]]),
    ]);

    return ($test->api)()->postJson('/api/communications/campaigns', ['name' => 'Boletín', 'channel' => 'email',
        'smtp_profile_id' => '10000000-0000-4000-8000-000000000001', 'subject' => 'Hola', 'text_format' => 'html', 'html' => '<p>Hola</p>',
        'audience' => ['holdout_percent' => 0], ...$overrides])->assertCreated()->json('data.id');
}

it('confirms the email with the tracking revision that was reviewed', function () {
    $id = trackedCampaign($this);
    goLiveForCampaigns($this);
    ($this->api)()->getJson("/api/communications/campaigns/{$id}/preview")->assertOk()
        ->assertJsonPath('data.tracking_revision', 7)->assertJsonPath('data.tracking_policy.clicks', true);

    // The preferences changed after the review: nothing is sent.
    $this->trackingRevision = 8;
    $confirm = ['confirm' => true, 'name' => 'Boletín', 'tracking_revision' => 7];
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", $confirm)->assertStatus(409)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'seguimiento cambiaron'));
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/send'));

    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", [...$confirm, 'tracking_revision' => 8])->assertOk();
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/send') && $request['tracking_revision'] === 8 && $request['revision'] === '5');
});

it('shows opens and clicks as Bridge measured them, keeping what it did not measure as null', function () {
    $id = trackedCampaign($this);
    goLiveForCampaigns($this);
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", ['confirm' => true, 'name' => 'Boletín'])->assertOk();
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk()->assertJsonPath('meta.stale', false);
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'include_tracking=true'));

    ($this->api)()->getJson("/api/communications/campaigns/{$id}/results")->assertOk()
        ->assertJsonPath('data.tracking.measurable', true)
        ->assertJsonPath('data.tracking.policy.window_days', 30)
        ->assertJsonPath('data.tracking.totals.automated_opens', 1)
        ->assertJsonPath('data.tracking.totals.likely_human_clicks', 1)
        ->assertJsonPath('data.tracking.totals.unknown_clicks', 0)
        ->assertJsonPath('data.tracking.totals.unsubscribed', null)
        // The SMTP server confirmed no delivery: the rate goes over the measured emails.
        ->assertJsonPath('data.delivery.delivered', 0)
        ->assertJsonPath('data.delivery.read', 1)
        ->assertJsonPath('data.delivery.read_rate', 0.5)
        ->assertJsonPath('data.metrics.funnel.read', 1)
        ->assertJsonPath('data.metrics.funnel.clicked', 1)
        ->assertJsonPath('data.metrics.reach.read', 1);
    $rows = ($this->api)()->getJson("/api/communications/campaigns/{$id}/recipients")->assertOk()->json('data');
    expect($rows[0])->toMatchArray(['status' => 'sent', 'opens' => 3, 'clicks' => 2])
        ->and($rows[1])->toMatchArray(['opens' => null, 'clicks' => null]);
});

it('keeps reading opens every hour until the window closes', function () {
    $id = trackedCampaign($this);
    goLiveForCampaigns($this);
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", ['confirm' => true, 'name' => 'Boletín'])->assertOk();
    $this->status = 'completed';
    $opens = fn () => asTenant($this->tenant, fn () => Campaign::query()->findOrFail($id)->tracking['unique_opens'] ?? null);
    $sync = function (int $unique) {
        $this->tracking['unique_opens'] = $unique;
        Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);
    };

    $this->travel(10)->days();
    $sync(2);
    expect($opens())->toBe(2);
    $sync(3); // Asked less than an hour ago.
    expect($opens())->toBe(2);
    $this->travel(61)->minutes();
    $sync(3);
    expect($opens())->toBe(3);

    // Bridge has nothing to say: the last known totals stay.
    $this->travel(2)->hours();
    $this->tracking = null;
    Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);
    expect($opens())->toBe(3);

    $this->tracking = ['policy' => $this->policy];
    $this->travel(20)->days();
    $sync(9);
    expect($opens())->toBe(3);
});

it('leaves the personal form links out of click tracking', function () {
    $form = asTenant($this->tenant, fn () => DataForm::query()->create([
        'key' => 'mascotas', 'name' => 'Mascotas', 'title' => 'Tus mascotas', 'account_fields' => ['email'], 'verification' => 'document_last4', 'link_days' => 15,
    ]));
    $id = trackedCampaign($this, ['form_id' => $form->id]);
    Http::assertSent(fn (HttpRequest $request) => $request->url() === CAMPAIGN_BRIDGE.'/campaigns' && $request['tracking'] === ['clicks' => false]);

    // Without the form, the company's preference applies again.
    ($this->api)()->putJson("/api/communications/campaigns/{$id}", ['name' => 'Boletín', 'channel' => 'email',
        'smtp_profile_id' => '10000000-0000-4000-8000-000000000001', 'subject' => 'Hola', 'text_format' => 'html', 'html' => '<p>Hola</p>',
        'audience' => ['holdout_percent' => 0]])->assertOk();
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && ! isset($request['tracking']));
});

/** The form of an email campaign that goes to a group of the Mailrelay account. */
function mailrelayForm(array $overrides = []): array
{
    return ['name' => 'Boletín', 'channel' => 'email', 'email_provider_profile_id' => '20000000-0000-4000-8000-000000000002', 'email_audience_id' => 42,
        'email_audience_name' => 'Clientes', 'subject' => 'Novedades para {{nombre}}', 'text_format' => 'html', 'html' => '<p>Hola {{nombre}}, te escribimos a {{correo}}</p>',
        'audience' => ['quick' => []], ...$overrides];
}

const TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

it('creates an email campaign for a Mailrelay group and shows who is left out', function () {
    $this->fields = [['key' => 'email', 'required' => true], ['key' => 'value:nombre', 'required' => true], ['key' => 'value:correo', 'required' => true]];
    fakeCampaignBridge($this, [CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/preview*' => Http::response(['recipients' => 2, 'send_enabled' => true, 'revision' => '5',
        'email_audience' => ['eligible' => 1, 'excluded' => 1]])]);

    $id = ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm())->assertCreated()
        ->assertJsonPath('data.email_audience_id', 42)->assertJsonPath('data.email_audience_name', 'Clientes')->assertJsonPath('data.smtp_profile_id', null)
        ->assertJsonPath('preview.email_audience', ['eligible' => 1, 'excluded' => 1])->assertJsonPath('preview.email_audience_error', null)
        ->json('data.id');

    Http::assertSent(fn (HttpRequest $request) => $request->url() === CAMPAIGN_BRIDGE.'/campaigns' && $request['email_audience_id'] === 42
        && $request['email_provider_profile_id'] === '20000000-0000-4000-8000-000000000002' && ! isset($request['smtp_profile_id'], $request['email_audience_name']));
    // {{correo}} is filled from the address column of the file.
    Http::assertSent(function (HttpRequest $request) {
        $mapping = json_decode((string) multipartField($request, 'mapping'), true);

        return str_ends_with($request->url(), '/recipients/import') && $mapping === ['email' => 0, 'value:nombre' => 1, 'value:correo' => 0];
    });

    // The draft can go back to SMTP: the account and the group are forgotten.
    ($this->api)()->putJson("/api/communications/campaigns/{$id}", [...mailrelayForm(), 'email_provider_profile_id' => null, 'email_audience_id' => null, 'email_audience_name' => null,
        'smtp_profile_id' => '10000000-0000-4000-8000-000000000001', 'html' => '<p>Hola {{nombre}}</p>'])
        ->assertOk()->assertJsonPath('data.email_provider_profile_id', null)->assertJsonPath('data.email_audience_name', null);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && isset($request['smtp_profile_id'])
        && ! isset($request['email_provider_profile_id']) && ! isset($request['email_audience_id']));
});

it('refuses what Mailrelay cannot send, before asking Bridge', function () {
    Http::fake();
    $refuse = fn (array $overrides, string $field) => ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm($overrides))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    $refuse(['email_audience_id' => null], 'email_audience_id');
    $refuse(['smtp_profile_id' => '10000000-0000-4000-8000-000000000001'], 'smtp_profile_id');
    $refuse(['subject' => 'Algo para {{producto_habitual}}'], 'html');
    $refuse(['html' => '<p>{{account.name}}</p>'], 'html');
    $form = asTenant($this->tenant, fn () => DataForm::query()->create(['name' => 'Datos', 'key' => 'datos', 'title' => 'Datos', 'fields' => [], 'is_active' => true]));
    $refuse(['form_id' => $form->id], 'form_id');
    // {{correo}} belongs to Mailrelay only.
    $refuse(['email_provider_profile_id' => null, 'email_audience_id' => null, 'email_audience_name' => null, 'smtp_profile_id' => '10000000-0000-4000-8000-000000000001'], 'html');
    Http::assertNothingSent();
});

it('publishes the inline images of a Mailrelay email and keeps them inline in the CRM', function () {
    config(['app.url' => 'https://api.rayo.test']);
    $this->fields = [['key' => 'email', 'required' => true]];
    fakeCampaignBridge($this, [CAMPAIGN_BRIDGE.'/campaigns/email-content/preview' => Http::response(['html' => '<p>Hola</p>', 'images' => [], 'skipped_images' => 0])]);
    $html = '<p>Hola <img src="data:image/png;base64,'.TINY_PNG.'"></p>';
    $path = '/api/email-images/pets/'.hash('sha256', (string) base64_decode(TINY_PNG)).'.png';

    ($this->api)()->postJson('/api/communications/campaigns/email-content', ['html' => $html, 'mailrelay' => true])->assertOk();
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/email-content/preview') && $request['hosted_images'] === true
        && $request['html'] === '<p>Hola <img src="https://api.rayo.test'.$path.'"></p>');

    $id = ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm(['html' => $html]))->assertCreated()->json('data.id');
    Http::assertSent(fn (HttpRequest $request) => $request->url() === CAMPAIGN_BRIDGE.'/campaigns' && str_contains($request['html'], 'src="https://api.rayo.test'.$path.'"'));
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertJsonPath('data.html', $html);

    // Anyone who got the email can load it; other names and companies answer 404.
    $image = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($image->streamedContent())->toBe((string) base64_decode(TINY_PNG));
    createTenant(['slug' => 'otra', 'plan' => 'growth']);
    $this->get(str_replace('/pets/', '/otra/', $path))->assertNotFound();
    $this->get('/api/email-images/pets/'.str_repeat('0', 64).'.png')->assertNotFound();
});

it('does not publish a file that is not an image, nor from a CRM without a public address', function () {
    Http::fake();
    config(['app.url' => 'https://api.rayo.test']);
    ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm(['html' => '<img src="data:image/png;base64,'.base64_encode('<script>').'">']))
        ->assertUnprocessable()->assertJsonPath('message', fn (string $message) => str_contains($message, 'dañada'));
    config(['app.url' => 'http://localhost']);
    ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm(['html' => '<img src="data:image/png;base64,'.TINY_PNG.'">']))
        ->assertUnprocessable()->assertJsonPath('message', fn (string $message) => str_contains($message, 'HTTPS'));
    expect(asTenant($this->tenant, fn () => Campaign::query()->count()))->toBe(0);
    Http::assertNotSent(fn (HttpRequest $request) => $request->method() !== 'GET');
});

it('does not send to a Mailrelay group nobody belongs to, or that Bridge could not check', function () {
    $this->fields = [['key' => 'email', 'required' => true]];
    $this->audience = ['email_audience' => ['eligible' => 0, 'excluded' => 2]];
    fakeCampaignBridge($this, [CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'/preview*' => fn () => Http::response(['recipients' => 2, 'send_enabled' => true, 'revision' => '5', ...$this->audience])]);
    goLiveForCampaigns($this);
    $id = ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm())->assertCreated()->json('data.id');
    $send = fn () => ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", ['confirm' => true, 'name' => 'Boletín']);

    $send()->assertConflict()->assertJsonPath('message', fn (string $message) => str_contains($message, 'Ningún destinatario'));
    $this->audience = ['email_audience_error' => ['code' => 'X', 'message' => 'El grupo ya no existe']];
    $send()->assertConflict()->assertJsonPath('message', fn (string $message) => str_contains($message, 'El grupo ya no existe'));
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/send'));
    $this->audience = ['email_audience' => ['eligible' => 1, 'excluded' => 1]];
    $send()->assertOk();
});

it('keeps why Mailrelay stopped a campaign, and only resumes SMS', function () {
    $this->fields = [['key' => 'email', 'required' => true]];
    $this->item = ['id' => CAMPAIGN_ID, 'status' => 'paused', 'pause_reason' => 'MAILRELAY_ACCOUNT_UNDER_REVIEW', 'provider_delivery' => ['phase' => 'rejected', 'error' => 'Account under review']];
    fakeCampaignBridge($this, [CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID.'*' => fn (HttpRequest $request) => $request->method() === 'GET' && $request->url() === CAMPAIGN_BRIDGE.'/campaigns/'.CAMPAIGN_ID
        ? Http::response(['item' => $this->item]) : null]);
    $id = ($this->api)()->postJson('/api/communications/campaigns', mailrelayForm())->assertCreated()->json('data.id');

    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertJsonPath('data.status', 'paused')
        ->assertJsonPath('data.pause_reason', 'MAILRELAY_ACCOUNT_UNDER_REVIEW')->assertJsonPath('data.provider_error', 'Account under review');
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/resume", ['confirm' => true])->assertConflict();
    $this->item = ['id' => CAMPAIGN_ID, 'status' => 'scheduled'];
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.editable', false);
});

/** A signed event from Bridge, as it calls the webhook of the company. */
function bridgeEvent(object $test, array $event): TestResponse
{
    $tenant = $test->tenant->refresh();
    BridgeSettings::save($tenant, new BridgeSettings('ah_live_test_key_9999', null, 'whsec_test', null, true));
    $body = json_encode(['id' => '1', 'channel' => 'email', 'data' => [], 'occurred_at' => now()->toIso8601String(), ...$event]);

    return $test->call('POST', '/api/webhooks/bridge/pets', [], [], [], [
        'HTTP_X_AVANTU_TIMESTAMP' => (string) time(),
        'HTTP_X_AVANTU_SIGNATURE' => 'sha256='.hash_hmac('sha256', time().'.'.$body, 'whsec_test'),
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

function emailConsent(object $test, string $name): ContactCommunicationPreference
{
    return asTenant($test->tenant, fn () => ContactCommunicationPreference::query()->where('channel', 'email')
        ->whereHas('contact', fn ($contact) => $contact->where('first_name', $name))->firstOrFail());
}

function sentEmailCampaign(object $test): int
{
    $id = trackedCampaign($test);
    goLiveForCampaigns($test);
    ($test->api)()->postJson("/api/communications/campaigns/{$id}/send", ['confirm' => true, 'name' => 'Boletín'])->assertOk();

    return $id;
}

it('withdraws the consent of who unsubscribes from a campaign, once, and leaves them out of the next one', function () {
    $this->unsubscribed = true;
    $id = sentEmailCampaign($this);
    // Somebody else uses the same address, written another way.
    asTenant($this->tenant, fn () => Contact::query()->where('first_name', 'Beto')->update(['email' => ' ANA@example.com ']));
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk();

    foreach (['Ana', 'Beto'] as $name) {
        expect(emailConsent($this, $name))->consent_status->toBe('withdrawn')->is_allowed->toBeFalse()->consent_source->toBe('Baja desde un correo');
    }
    expect(($this->api)()->getJson("/api/communications/campaigns/{$id}/recipients")->json('data.0.unsubscribed_at'))->not->toBeNull()
        ->and(asTenant($this->tenant, fn () => AccountActivity::query()->where('title', 'Ya no recibe correos')->count()))->toBe(2)
        // The other channels stay.
        ->and(asTenant($this->tenant, fn () => ContactCommunicationPreference::query()->where('channel', 'whatsapp')->where('is_allowed', true)->count()))->toBe(2);
    ($this->api)()->postJson('/api/communications/campaigns', ['name' => 'Otro', 'channel' => 'email', 'smtp_profile_id' => '10000000-0000-4000-8000-000000000001',
        'subject' => 'Hola', 'text' => 'Hola', 'audience' => ['holdout_percent' => 0]])->assertUnprocessable();

    // She consents again: the old opt-out, still in Bridge's results, does not take it away.
    $ana = emailConsent($this, 'Ana');
    asTenant($this->tenant, fn () => $ana->update(['consent_status' => 'granted', 'is_allowed' => true]));
    Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);
    expect(emailConsent($this, 'Ana')->consent_status)->toBe('granted');
});

it('applies opt-outs and spam reports as soon as Bridge notifies them', function () {
    sentEmailCampaign($this);
    $event = fn (string $type, string $recipient) => bridgeEvent($this, ['type' => $type, 'campaign_id' => CAMPAIGN_ID, 'recipient_id' => null, 'data' => ['email' => $recipient]]);

    $event('email.unsubscribed', 'ana@example.com')->assertOk()->assertJsonPath('applied', 1);
    $event('email.unsubscribed', 'ana@example.com')->assertOk()->assertJsonPath('applied', 0);
    $event('email.spam_reported', 'beto@example.com')->assertOk()->assertJsonPath('applied', 1);
    expect(emailConsent($this, 'Ana')->consent_source)->toBe('Baja desde un correo')
        ->and(emailConsent($this, 'Beto')->consent_source)->toBe('Marcó un correo como spam');

    // Opens are read again from Bridge in the next sync, without waiting an hour.
    $campaign = fn () => asTenant($this->tenant, fn () => Campaign::query()->firstOrFail());
    Artisan::call('tenants:run', ['artisan_command' => 'campaigns:sync']);
    expect($campaign()->tracking_checked_at)->not->toBeNull();
    $event('email.opened', 'ana@example.com')->assertOk();
    expect($campaign()->tracking_checked_at)->toBeNull();
});

it('registers in Bridge each withdrawal of the CRM once, and tries again the ones it refused', function () {
    $this->answer = 403;
    fakeCampaignBridge($this, [CAMPAIGN_BRIDGE.'/email-marketing-exclusions' => fn () => Http::response(['ok' => true], $this->answer)]);
    $run = fn () => Artisan::call('tenants:run', ['artisan_command' => 'communications:bridge-sync']);
    $sent = fn () => Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/email-marketing-exclusions'))->map(fn (array $pair) => $pair[0]['email'])->all();
    $pending = fn () => ($this->api)()->getJson('/api/communications/bridge')->assertOk()->json('data.pending_opt_outs');
    $run();
    expect($sent())->toBe([]);

    $ana = emailConsent($this, 'Ana');
    ($this->api)()->putJson("/api/accounts/{$ana->account_id}/contacts/{$ana->contact_id}/preferences", ['channels' => ['email', 'whatsapp'], 'consent_status' => 'withdrawn'])->assertOk();
    $run();
    expect($sent())->toBe(['ana@example.com'])->and($pending())->toBe(1);

    $this->answer = 200;
    $run();
    $run();
    expect($sent())->toBe(['ana@example.com', 'ana@example.com'])->and($pending())->toBe(0);

    // A new address or a new Bridge key has to be registered too.
    asTenant($this->tenant, fn () => Contact::query()->whereKey($ana->contact_id)->update(['email' => 'nueva@example.com']));
    $run();
    BridgeSettings::save($this->tenant->refresh(), new BridgeSettings('ah_live_other_key_1111', null));
    $run();
    expect(array_slice($sent(), 2))->toBe(['nueva@example.com', 'nueva@example.com']);
});

it('does not send to who withdrew the consent after the list was built', function () {
    $id = trackedCampaign($this);
    goLiveForCampaigns($this);
    $ana = emailConsent($this, 'Ana');
    asTenant($this->tenant, fn () => $ana->update(['consent_status' => 'withdrawn', 'is_allowed' => false]));
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/send", ['confirm' => true, 'name' => 'Boletín'])->assertStatus(409)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'retiró su consentimiento'));
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/send'));
});

it('sends again only the refused emails Bridge offers, as they were reviewed', function () {
    $id = sentEmailCampaign($this);
    $this->retry = ['revision' => '12345', 'count' => 3, 'previous_retries' => 0];
    $body = ['confirm' => true, 'revision' => '12345', 'count' => 3];
    ($this->api)()->getJson("/api/communications/campaigns/{$id}")->assertOk()->assertJsonPath('data.email_retry', ['count' => 3, 'revision' => '12345']);
    actingInTenant(memberOf($this->tenant), $this->tenant)->postJson("/api/communications/campaigns/{$id}/retry", $body)->assertForbidden();

    // Somebody withdrew meanwhile and Bridge does not know yet: nothing is sent.
    $beto = emailConsent($this, 'Beto');
    asTenant($this->tenant, fn () => $beto->update(['consent_status' => 'withdrawn', 'is_allowed' => false]));
    $this->exclusions = 403;
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/retry", $body)->assertStatus(409);
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/retry'));
    $this->exclusions = 200;

    $this->retryAnswer = 409;
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/retry", $body)->assertStatus(409)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'rechazos cambiaron'));

    $this->retryAnswer = 202;
    $this->retry = null;
    ($this->api)()->postJson("/api/communications/campaigns/{$id}/retry", $body)->assertOk()->assertJsonPath('data.email_retry', null);
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/retry') && $request->data() === $body);
});

it('still notifies campaigns when the key may not read the email events', function () {
    config(['app.url' => 'https://crm.example.com']);
    Http::fake([CAMPAIGN_BRIDGE.'/campaign-event-subscriptions' => fn (HttpRequest $request) => isset($request['email_scope'])
        ? Http::response(['error' => ['message' => 'x']], 403)
        : Http::response(['item' => ['id' => 'bbbbbbbb-0000-4000-8000-000000000001'], 'secret' => 'whsec_test'], 201)]);
    ($this->api)()->postJson('/api/communications/bridge/webhook')->assertOk()
        ->assertJsonPath('data.webhook_configured', true)->assertJsonPath('data.webhook_emails', false);
});
