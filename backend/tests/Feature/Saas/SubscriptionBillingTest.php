<?php

use App\Domain\Billing\Actions\RunBilling;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Models\SubscriptionInvoice;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['billing.trial_days' => 14, 'billing.issue_days_before' => 7, 'billing.grace_days' => 7, 'billing.webhook_secret' => 'whsec-test']);
    $this->travelTo(Carbon::parse('2027-01-10 12:00:00'));
});

function subscriptionOf(Tenant $tenant): Subscription
{
    return Subscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
}

it('starts every new tenant with a subscription priced by its plan', function () {
    $active = createTenant(['plan' => 'growth']);
    $trial = createTenant(['plan' => 'starter', 'status' => 'trial']);

    $subscription = subscriptionOf($active);
    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and((float) $subscription->price)->toBe(490000.0)
        ->and($subscription->current_period_end->toDateString())->toBe('2027-02-10')
        ->and($subscription->invoices()->count())->toBe(1)
        ->and($subscription->invoices()->first()->due_on->toDateString())->toBe('2027-01-17');

    $trialSubscription = subscriptionOf($trial);
    expect($trialSubscription->status)->toBe(SubscriptionStatus::Trialing)
        ->and($trialSubscription->trial_ends_at->toDateString())->toBe('2027-01-24')
        ->and($trial->refresh()->trial_ends_at->toDateString())->toBe('2027-01-24')
        ->and($trialSubscription->invoices()->count())->toBe(0);
});

it('bills the end of a trial and converts it once paid', function () {
    $tenant = createTenant(['plan' => 'starter', 'status' => 'trial']);
    $run = app(RunBilling::class);

    $run->handle();
    expect(SubscriptionInvoice::query()->count())->toBe(0);

    $this->travelTo(Carbon::parse('2027-01-18 06:00:00'));
    $run->handle();
    $invoice = SubscriptionInvoice::query()->sole();
    expect($invoice->due_on->toDateString())->toBe('2027-01-24')
        ->and($invoice->period_start->toDateString())->toBe('2027-01-24')
        ->and((float) $invoice->amount)->toBe(190000.0)
        ->and($invoice->number)->toStartWith('AVT-');

    $run->handle(); // idempotent
    expect(SubscriptionInvoice::query()->count())->toBe(1);

    Sanctum::actingAs(User::factory()->superadmin()->create());
    $this->postJson("/api/admin/tenants/{$tenant->id}/invoices/{$invoice->id}/pay", ['payment_method' => 'Transferencia', 'reference' => 'TRX-1'])
        ->assertOk()->assertJsonPath('data.status', 'paid');

    $this->travelTo(Carbon::parse('2027-01-24 13:00:00'));
    $run->handle();
    $subscription = subscriptionOf($tenant);
    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->current_period_start->toDateString())->toBe('2027-01-24')
        ->and($subscription->current_period_end->toDateString())->toBe('2027-02-24')
        ->and($tenant->refresh()->status)->toBe(TenantStatus::Active);
});

it('marks unpaid tenants past due, suspends them after the grace days and reactivates them on payment', function () {
    $tenant = createTenant(['plan' => 'growth']);
    $owner = ownerOf($tenant);
    $invoice = SubscriptionInvoice::query()->sole(); // due 2027-01-17
    $run = app(RunBilling::class);

    $this->travelTo(Carbon::parse('2027-01-18 06:00:00'));
    $run->handle();
    expect(subscriptionOf($tenant)->status)->toBe(SubscriptionStatus::PastDue)
        ->and($tenant->refresh()->status)->toBe(TenantStatus::Active);
    actingInTenant($owner, $tenant)->getJson('/api/tenant')
        ->assertJsonPath('data.billing.status', 'past_due')
        ->assertJsonPath('data.billing.suspends_on', '2027-01-25');

    $this->travelTo(Carbon::parse('2027-01-25 06:00:00'));
    $run->handle();
    expect(subscriptionOf($tenant)->status)->toBe(SubscriptionStatus::Suspended)
        ->and($tenant->refresh()->status)->toBe(TenantStatus::Suspended);

    // Suspended: the CRM is closed, but the administrators still see the tenant and what to pay.
    actingInTenant($owner, $tenant)->getJson('/api/accounts')->assertForbidden();
    actingInTenant($owner, $tenant)->getJson('/api/tenant')->assertOk()->assertJsonPath('data.status', 'suspended');
    actingInTenant($owner, $tenant)->getJson('/api/billing')->assertOk()
        ->assertJsonPath('data.subscription.status', 'suspended')
        ->assertJsonPath('data.invoices.0.number', $invoice->number)
        ->assertJsonPath('data.invoices.0.overdue', true)
        ->assertJsonPath('data.balance_due', 490000);

    // The gateway confirms the payment: the tenant is back right away.
    $body = json_encode(['invoice' => $invoice->number, 'status' => 'paid', 'reference' => 'PSE-99', 'method' => 'PSE']);
    $this->call('POST', '/api/webhooks/billing', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_BILLING_SIGNATURE' => 'bad'], $body)->assertUnauthorized();
    $this->call('POST', '/api/webhooks/billing', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body, 'whsec-test')], $body)
        ->assertOk()->assertJsonPath('data.status', 'paid');
    $this->call('POST', '/api/webhooks/billing', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_BILLING_SIGNATURE' => hash_hmac('sha256', $body, 'whsec-test')], $body)
        ->assertOk();

    expect(subscriptionOf($tenant)->status)->toBe(SubscriptionStatus::Active)
        ->and($tenant->refresh()->status)->toBe(TenantStatus::Active)
        ->and($invoice->refresh()->gateway_ref)->toBe('PSE-99');
    actingInTenant($owner, $tenant)->getJson('/api/accounts')->assertOk();
});

it('lets the superadmin void invoices, change prices and keep the plan in sync', function () {
    $tenant = createTenant(['plan' => 'starter']);
    $invoice = SubscriptionInvoice::query()->sole();
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $this->patchJson("/api/admin/tenants/{$tenant->id}", ['plan' => 'enterprise'])->assertOk()
        ->assertJsonPath('data.subscription.plan', 'enterprise')
        ->assertJsonPath('data.subscription.price', 1290000);
    $this->patchJson("/api/admin/tenants/{$tenant->id}/billing", ['price' => 990000, 'billing_cycle' => 'yearly'])->assertOk()
        ->assertJsonPath('data.price', 990000)->assertJsonPath('data.billing_cycle', 'yearly');

    $this->postJson("/api/admin/tenants/{$tenant->id}/invoices/{$invoice->id}/void", ['notes' => 'Cortesía de lanzamiento'])->assertOk()
        ->assertJsonPath('data.status', 'void');
    $this->postJson("/api/admin/tenants/{$tenant->id}/invoices/{$invoice->id}/pay", ['payment_method' => 'Transferencia'])->assertUnprocessable();

    $this->getJson("/api/admin/tenants/{$tenant->id}/billing")->assertOk()->assertJsonPath('data.invoices.0.status', 'void');
    $this->getJson('/api/admin/tenants')->assertOk()->assertJsonPath('data.0.subscription.status', 'active');

    // Another tenant's invoice cannot be reached through this tenant.
    $other = createTenant(['plan' => 'growth']);
    $otherInvoice = SubscriptionInvoice::query()->where('tenant_id', $other->id)->sole();
    $this->postJson("/api/admin/tenants/{$tenant->id}/invoices/{$otherInvoice->id}/pay", ['payment_method' => 'X'])->assertNotFound();
});

it('starts subscriptions without a backdated invoice for tenants that existed before billing', function () {
    $tenant = Tenant::factory()->create(['plan' => 'growth']);

    expect(app(RunBilling::class)->handle())->toMatchArray(['started' => 1]);
    $subscription = subscriptionOf($tenant);
    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->invoices()->count())->toBe(0);
});

it('shows each tenant only its own subscription', function () {
    $tenant = createTenant(['plan' => 'growth']);
    $other = createTenant(['plan' => 'enterprise']);
    $member = memberOf($tenant);

    actingInTenant(ownerOf($tenant), $tenant)->getJson('/api/billing')->assertOk()
        ->assertJsonPath('data.subscription.plan', 'growth')
        ->assertJsonCount(1, 'data.invoices');
    actingInTenant($member, $tenant)->getJson('/api/billing')->assertForbidden();
    actingInTenant(ownerOf($tenant), $other)->getJson('/api/billing')->assertForbidden();
    actingInTenant(ownerOf($tenant), $tenant)->putJson('/api/billing', ['billing_name' => 'X', 'billing_email' => 'no-es-email'])->assertUnprocessable();
});

it('rejects billing webhooks when no secret is configured', function () {
    config(['billing.webhook_secret' => null]);
    $this->postJson('/api/webhooks/billing', ['invoice' => 'AVT-000001', 'status' => 'paid'])->assertNotFound();
});
