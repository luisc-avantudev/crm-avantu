<?php

use App\Domain\Forms\Actions\IssueFormLink;
use App\Domain\Tenancy\CustomDomains\CustomDomain;
use App\Domain\Tenancy\CustomDomains\DnsLookup;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/** DNS answers kept in memory for the tests. */
class FakeDnsLookup implements DnsLookup
{
    /** @var array<string, list<string>> */
    public array $txt = [];

    /** @var array<string, string> */
    public array $cname = [];

    public function txt(string $name): array
    {
        return $this->txt[$name] ?? [];
    }

    public function cname(string $name): ?string
    {
        return $this->cname[$name] ?? null;
    }
}

beforeEach(function () {
    config(['app.root_domain' => 'rayocrm.com', 'app.custom_domain_scheme' => 'https', 'app.tenant_front_url' => 'https://{tenant}.rayocrm.com']);
    $this->dns = new FakeDnsLookup;
    app()->instance(DnsLookup::class, $this->dns);
    $this->admin = User::factory()->superadmin()->create();
    $this->tenant = createTenant(['slug' => 'laholandapets', 'name' => 'La Holanda Pets']);
    $this->other = createTenant(['slug' => 'otra']);
});

it('normalizes and validates what the administrator types', function () {
    expect(CustomDomain::normalize(' https://CRM.LaHolandaPets.com:443/login '))->toBe('crm.laholandapets.com')
        ->and(CustomDomain::normalize('crm.laholandapets.com.'))->toBe('crm.laholandapets.com')
        ->and(CustomDomain::isAllowed('crm.laholandapets.com'))->toBeTrue()
        ->and(CustomDomain::isAllowed('laholandapets.com'))->toBeTrue()
        ->and(CustomDomain::isAllowed('otra.rayocrm.com'))->toBeFalse()
        ->and(CustomDomain::isAllowed('rayocrm.com'))->toBeFalse()
        ->and(CustomDomain::isAllowed('localhost'))->toBeFalse()
        ->and(CustomDomain::isAllowed('10.0.0.1'))->toBeFalse()
        ->and(CustomDomain::isAllowed('no es dominio'))->toBeFalse();
});

it('lets only the platform administrator set the domain, unverified at first', function () {
    Sanctum::actingAs(ownerOf($this->tenant));
    $this->putJson("/api/admin/tenants/{$this->tenant->id}/domain", ['domain' => 'crm.laholandapets.com'])->assertForbidden();

    Sanctum::actingAs($this->admin);
    $this->putJson("/api/admin/tenants/{$this->tenant->id}/domain", ['domain' => 'https://CRM.laholandapets.com/'])
        ->assertOk()
        ->assertJsonPath('data.domain', 'crm.laholandapets.com')
        ->assertJsonPath('data.verified', false)
        ->assertJsonPath('data.front_url', 'https://laholandapets.rayocrm.com')
        ->assertJsonPath('data.records.0', ['type' => 'CNAME', 'name' => 'crm.laholandapets.com', 'value' => 'laholandapets.rayocrm.com'])
        ->assertJsonPath('data.records.1.name', '_rayocrm.crm.laholandapets.com');

    $this->putJson("/api/admin/tenants/{$this->tenant->id}/domain", ['domain' => 'otra.rayocrm.com'])
        ->assertUnprocessable()->assertJsonValidationErrors('domain');
    $this->putJson("/api/admin/tenants/{$this->other->id}/domain", ['domain' => 'crm.laholandapets.com'])
        ->assertUnprocessable()->assertJsonValidationErrors(['domain' => 'Ese dominio ya está configurado en otra empresa.']);

    // An unverified domain serves nobody.
    $this->getJson('/api/tenant-domains/crm.laholandapets.com')->assertNotFound();
});

it('verifies the domain with a CNAME to the company subdomain', function () {
    Sanctum::actingAs($this->admin);
    $this->putJson("/api/admin/tenants/{$this->tenant->id}/domain", ['domain' => 'crm.laholandapets.com'])->assertOk();

    $this->dns->cname['crm.laholandapets.com'] = 'otra.rayocrm.com';
    $this->postJson("/api/admin/tenants/{$this->tenant->id}/domain/verify")
        ->assertUnprocessable()->assertJsonValidationErrors('domain');
    expect($this->tenant->fresh()?->custom_domain_verified_at)->toBeNull();

    $this->dns->cname['crm.laholandapets.com'] = 'laholandapets.rayocrm.com';
    $this->postJson("/api/admin/tenants/{$this->tenant->id}/domain/verify")
        ->assertOk()
        ->assertJsonPath('data.verified', true)
        ->assertJsonPath('data.check.cname', true)
        ->assertJsonPath('data.front_url', 'https://crm.laholandapets.com');

    $this->getJson('/api/tenant-domains/CRM.laholandapets.com')
        ->assertOk()
        ->assertJsonPath('data', ['slug' => 'laholandapets', 'name' => 'La Holanda Pets']);
});

it('verifies the domain with the TXT token, and starts over when the domain changes', function () {
    Sanctum::actingAs($this->admin);
    $token = $this->putJson("/api/admin/tenants/{$this->tenant->id}/domain", ['domain' => 'laholandapets.com'])->json('data.records.1.value');

    $this->dns->txt['_rayocrm.laholandapets.com'] = ['otro-valor', $token];
    $this->postJson("/api/admin/tenants/{$this->tenant->id}/domain/verify")->assertOk()->assertJsonPath('data.check.txt', true);
    $this->getJson('/api/tenant-domains/laholandapets.com')->assertOk();

    $newToken = $this->putJson("/api/admin/tenants/{$this->tenant->id}/domain", ['domain' => 'crm.laholandapets.com'])
        ->assertJsonPath('data.verified', false)->json('data.records.1.value');
    expect($newToken)->not->toBe($token);
    $this->getJson('/api/tenant-domains/laholandapets.com')->assertNotFound();

    $this->deleteJson("/api/admin/tenants/{$this->tenant->id}/domain")->assertOk()->assertJsonPath('data.domain', null);
    expect($this->tenant->fresh()?->custom_domain)->toBeNull();
});

it('accepts a verified own domain as a CORS origin, and no other', function () {
    $this->tenant->forceFill(['custom_domain' => 'crm.laholandapets.com', 'custom_domain_verified_at' => now()])->save();
    $this->other->forceFill(['custom_domain' => 'crm.otra.com'])->save();

    $preflight = fn (string $origin) => $this->call('OPTIONS', '/api/auth/login', server: [
        'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);

    expect($preflight('https://crm.laholandapets.com')->headers->get('Access-Control-Allow-Origin'))->toBe('https://crm.laholandapets.com')
        ->and($preflight('https://crm.otra.com')->headers->get('Access-Control-Allow-Origin'))->toBeNull()
        ->and($preflight('https://evil.example.com')->headers->get('Access-Control-Allow-Origin'))->toBeNull();

    // The lookup answers any origin, so an unknown domain can say so.
    $this->getJson('/api/tenant-domains/crm.otra.com', ['Origin' => 'https://crm.otra.com'])
        ->assertNotFound()
        ->assertHeader('Access-Control-Allow-Origin', '*');
});

it('sends form links on the verified own domain', function () {
    expect(asTenant($this->tenant, fn () => IssueFormLink::url('abc')))->toBe('https://laholandapets.rayocrm.com/f/abc');

    $this->tenant->forceFill(['custom_domain' => 'crm.laholandapets.com', 'custom_domain_verified_at' => now()])->save();

    expect(asTenant($this->tenant->fresh(), fn () => IssueFormLink::url('abc')))->toBe('https://crm.laholandapets.com/f/abc');
});
