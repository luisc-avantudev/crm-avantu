<?php

use App\Domain\Identity\Permissions;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/** A real PNG made by hand: the PHP image has no GD, which UploadedFile::fake()->image() needs. */
function pngUpload(string $name, int $width, int $height): UploadedFile
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return UploadedFile::fake()->createWithContent($name, "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', pack('NNC5', $width, $height, 8, 0, 0, 0, 0))
        .$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xff", $width), $height)))
        .$chunk('IEND', ''));
}

beforeEach(function () {
    // The tenant disk builds its own copy of the disk it wraps, so Storage::fake() does not reach it.
    config(['filesystems.disks.local.root' => storage_path('framework/testing/branding')]);
    Storage::forgetDisk(['local', 'tenant']);
    $this->tenant = createTenant(['slug' => 'laholandapets']);
    $this->other = createTenant(['slug' => 'otra']);
});

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/branding')));

it('lets the owner change the color and the logo, and shows them to anyone', function () {
    $this->getJson('/api/tenant-branding/laholandapets')->assertOk()->assertExactJson(['data' => ['color' => null, 'logo_path' => null]]);
    $this->getJson('/api/tenant-branding/laholandapets/logo')->assertNotFound();

    actingInTenant(ownerOf($this->tenant), $this->tenant)
        ->post('/api/tenant/branding', ['color' => '#E4002B', 'logo' => pngUpload('logo.png', 200, 80)], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.color', '#e4002b');

    $path = $this->getJson('/api/tenant-branding/laholandapets')->assertOk()->json('data.logo_path');
    expect($path)->toStartWith('/tenant-branding/laholandapets/logo?v=');
    $this->get('/api'.$path)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Another company is untouched, and an unknown one looks the same as it.
    $this->getJson('/api/tenant-branding/otra')->assertExactJson(['data' => ['color' => null, 'logo_path' => null]]);
    $this->getJson('/api/tenant-branding/no-existe')->assertOk()->assertExactJson(['data' => ['color' => null, 'logo_path' => null]]);
});

it('replaces and removes the logo without leaving files, and resets the color', function () {
    $owner = ownerOf($this->tenant);
    $post = fn (array $data) => actingInTenant($owner, $this->tenant)->post('/api/tenant/branding', $data, ['Accept' => 'application/json']);
    $files = fn (): array => asTenant($this->tenant, fn () => Storage::disk('tenant')->allFiles('branding'));

    $first = $post(['color' => '#e4002b', 'logo' => pngUpload('a.png', 100, 100)])->json('data.logo_path');
    $second = $post(['logo' => pngUpload('b.png', 100, 100)])->assertJsonPath('data.color', '#e4002b')->json('data.logo_path');
    expect($second)->not->toBe($first)->and($files())->toHaveCount(1);

    $post(['color' => null, 'remove_logo' => '1'])->assertOk()->assertExactJson(['data' => ['color' => null, 'logo_path' => null]]);
    expect($files())->toBe([]);
});

it('refuses anyone who is not an owner of that company', function () {
    $data = ['color' => '#e4002b'];
    $this->withHeader('X-Tenant', 'laholandapets')->postJson('/api/tenant/branding', $data)->assertUnauthorized();

    foreach ([Permissions::ROLE_ADMIN, Permissions::ROLE_MEMBER] as $role) {
        actingInTenant(memberOf($this->tenant, $role), $this->tenant)->postJson('/api/tenant/branding', $data)->assertForbidden();
    }

    actingInTenant(ownerOf($this->other), $this->tenant)->postJson('/api/tenant/branding', $data)->assertForbidden();
    actingInTenant(User::factory()->superadmin()->create(), $this->tenant)->postJson('/api/tenant/branding', $data)->assertForbidden();

    expect($this->tenant->fresh()?->brand_color)->toBeNull();
});

it('rejects colors and files that are not valid', function (array $data, string $field) {
    actingInTenant(ownerOf($this->tenant), $this->tenant)
        ->post('/api/tenant/branding', $data, ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'color name' => [['color' => 'red'], 'color'],
    'css injection' => [['color' => '#fff;}body{}'], 'color'],
    'svg' => fn () => [['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"/>')], 'logo'],
    'html named png' => fn () => [['logo' => UploadedFile::fake()->createWithContent('logo.png', '<script>alert(1)</script>')], 'logo'],
    'too heavy' => fn () => [['logo' => pngUpload('logo.png', 100, 100)->size(1025)], 'logo'],
    'too small' => fn () => [['logo' => pngUpload('logo.png', 10, 10)], 'logo'],
]);
