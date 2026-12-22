<?php

use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Jobs\SendWhatsAppFile;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Communications\WhatsApp\BridgeLine;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

const BRIDGE_FILES_API = 'https://bridge.avantu.tech/api/v1';

beforeEach(function () {
    Sleep::fake();
    Queue::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant)->withHeader('Accept', 'application/json');
    BridgeSettings::save($this->tenant, new BridgeSettings('ah_live_key_1234', now()->toIso8601String()));
    BridgeLine::save($this->tenant, new BridgeLine('1098765', 'Principal', '+57 300 000 0000', now()->toIso8601String()));
    $this->id = asTenant($this->tenant, fn () => WhatsAppConversation::query()->create(['phone_number_id' => '1098765', 'contact_id' => '573001234567', 'last_inbound_at' => now()])->id);
    $this->job = ['id' => 'job-1', 'status' => 'queued'];
    Http::fake([
        BRIDGE_FILES_API.'/media' => Http::response(['item' => ['id' => 'job-1', 'status' => 'queued']], 202),
        BRIDGE_FILES_API.'/meta-management-jobs/job-1' => fn () => is_int($this->job) ? Http::response([], $this->job) : Http::response(['item' => $this->job]),
        BRIDGE_FILES_API.'/messages' => Http::response(['item' => ['id' => 'hub-7', 'status' => 'queued']], 202),
    ]);
    $this->pdf = UploadedFile::fake()->createWithContent('Catálogo 2026.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n");
    $this->send = fn (UploadedFile $file, array $data = []) => ($this->api)()->post("/api/conversations/{$this->id}/files", ['file' => $file, ...$data]);
    $this->work = function (): SendWhatsAppFile {
        $id = asTenant($this->tenant, fn () => WhatsAppMessage::query()->sole()->id);
        $job = (new SendWhatsAppFile($id, 'job-1'))->withFakeQueueInteractions();
        asTenant($this->tenant, fn () => app()->call([$job, 'handle']));

        return $job;
    };
    $this->message = fn (): WhatsAppMessage => asTenant($this->tenant, fn () => WhatsAppMessage::query()->sole());
    $this->sentToCustomer = fn () => Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages'));
});

it('sends a file once Bridge has loaded it', function () {
    ($this->send)($this->pdf, ['caption' => 'Te comparto el catálogo'])->assertCreated()
        ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.content', 'Te comparto el catálogo')
        ->assertJsonPath('data.attachments', [['type' => 'document', 'url' => null, 'name' => 'Catálogo 2026.pdf']]);
    Queue::assertPushed(SendWhatsAppFile::class, fn (SendWhatsAppFile $job) => $job->bridgeJobId === 'job-1');

    ($this->work)()->assertReleased();
    expect(($this->sentToCustomer)())->toHaveCount(0);

    // Bridge down for a moment while asking: nothing was sent, so it asks again.
    $this->job = 503;
    ($this->work)()->assertReleased();

    $this->job = ['id' => 'job-1', 'status' => 'succeeded', 'result' => ['media' => ['id' => '555']]];
    ($this->work)()->assertNotReleased();
    ($this->work)()->assertNotReleased();
    expect(($this->sentToCustomer)())->toHaveCount(1)->and(($this->message)()->bridge_message_id)->toBe('hub-7');
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages') && $request['to'] === '573001234567'
        && $request['message']['type'] === 'document' && $request['message']['document'] === ['id' => '555', 'caption' => 'Te comparto el catálogo', 'filename' => 'Catálogo 2026.pdf']);
});

it('marks the file as not delivered when Meta refuses it, and never sends it twice', function () {
    ($this->send)($this->pdf)->assertCreated();
    $this->job = ['id' => 'job-1', 'status' => 'failed', 'error' => ['message' => 'Unsupported']];
    ($this->work)()->assertNotReleased();
    expect(($this->message)()->only('status', 'error'))->toBe(['status' => 'failed', 'error' => 'Meta no aceptó el archivo. (Unsupported)']);

    // A worker that died while sending leaves the file claimed: it is reported, not repeated.
    asTenant($this->tenant, fn () => WhatsAppMessage::query()->update(['status' => 'queued', 'error' => null, 'media' => json_encode(['filename' => 'a.pdf', 'id' => '555'])]));
    $this->job = ['id' => 'job-1', 'status' => 'succeeded', 'result' => ['media' => ['id' => '555']]];
    ($this->work)();
    expect(($this->sentToCustomer)())->toHaveCount(0)->and(($this->message)()->status)->toBe('failed');
});

it('only accepts what WhatsApp takes, inside the 24 hours', function () {
    ($this->send)(UploadedFile::fake()->createWithContent('programa.exe', 'MZ'))->assertJsonValidationErrors('file');
    // A real upload: the fake ones report the type from the name instead of the content.
    $disguised = tempnam(sys_get_temp_dir(), 'crm');
    file_put_contents($disguised, '<?php echo 1;');
    ($this->send)(new UploadedFile($disguised, 'foto.jpg', 'image/jpeg', null, true))->assertJsonValidationErrors('file');
    unlink($disguised);
    ($this->send)(UploadedFile::fake()->create('foto.jpg', 5121, 'image/jpeg'))->assertJsonValidationErrors('file');
    ($this->send)(UploadedFile::fake()->createWithContent('nota.mp3', "ID3\x03\x00\x00\x00\x00\x00\x00\xff\xfb\x90\x00"), ['caption' => 'Hola'])->assertJsonValidationErrors('caption');
    asTenant($this->tenant, fn () => WhatsAppConversation::query()->update(['last_inbound_at' => now()->subDays(2)]));
    ($this->send)($this->pdf)->assertUnprocessable();
    Http::assertNothingSent();
    expect(asTenant($this->tenant, fn () => WhatsAppMessage::query()->count()))->toBe(0);
});

it('does not let another company or a member without permission send files', function () {
    $other = createTenant(['slug' => 'other', 'plan' => 'growth']);
    BridgeSettings::save($other, new BridgeSettings('ah_live_key_9999', now()->toIso8601String()));
    BridgeLine::save($other, new BridgeLine('1098765', 'Principal', null, now()->toIso8601String()));
    actingInTenant(ownerOf($other), $other)->post("/api/conversations/{$this->id}/files", ['file' => $this->pdf], ['Accept' => 'application/json'])->assertNotFound();
    actingInTenant(memberOf($this->tenant), $this->tenant)->post("/api/conversations/{$this->id}/files", ['file' => $this->pdf], ['Accept' => 'application/json'])->assertForbidden();
    Http::assertNothingSent();
});
