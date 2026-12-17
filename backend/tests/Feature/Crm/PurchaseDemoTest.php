<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Accounts\Models\Order;
use App\Domain\Accounts\Models\Product;
use App\Domain\Analytics\Support\Holdout;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Demo\Actions\DeletePurchaseDemo;
use App\Domain\Demo\Actions\LoadPurchaseDemo;
use App\Domain\Demo\PurchaseDemoData;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\InventoryLevel;
use App\Domain\Integrations\Models\StockAlert;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| Demo purchase history: fictitious data loaded through the real eSuite sync
| into a tenant of its own, and removed with it.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-12-11 12:00:00');
});

function inDemo(Closure $callback): mixed
{
    return app(TenantContext::class)->run(Tenant::query()->where('slug', LoadPurchaseDemo::SLUG)->firstOrFail(), $callback);
}

it('generates the same history for the same seed and day', function () {
    $today = CarbonImmutable::parse('2026-12-11', 'America/Bogota');
    $first = new PurchaseDemoData(7, 40, $today);
    $second = new PurchaseDemoData(7, 40, $today);
    $control = fn (string $journey, string $document) => (int) substr($document, -1) === 0;

    expect($first->providers())->toBe($second->providers())
        ->and($first->history($control))->toBe($second->history($control));

    $history = (new PurchaseDemoData(7, 40, $today))->history($control);
    $dates = array_map(fn (array $invoice) => $invoice['recibo']['fecha'], $history['invoices']);
    expect(max($dates))->toBeLessThan('2026-12-11')
        ->and(min($dates))->toBeGreaterThanOrEqual('2025-12-11')
        ->and($dates)->toBe(collect($dates)->sort()->all()); // ids follow the dates, as in eSuite
});

it('loads a demo tenant through the eSuite sync, idempotently', function () {
    $result = app(LoadPurchaseDemo::class)->handle(customers: 15);

    expect($result['created'])->toBeTrue()
        ->and($result['invoices'])->toBeGreaterThan(50)
        ->and($result['reminders'])->toBeGreaterThan(0);

    $tenant = Tenant::query()->where('slug', LoadPurchaseDemo::SLUG)->firstOrFail();
    expect(DeletePurchaseDemo::isDemo($tenant))->toBeTrue()
        ->and($tenant->industry_pack)->toBe('retail-mascotas');

    $counts = inDemo(function () {
        // Same contract as the real connector: source esuite, invoice number as external_id.
        expect(Order::query()->where('source', '!=', 'esuite')->exists())->toBeFalse()
            ->and(Order::query()->where('external_id', 'not like', 'DEMO%')->exists())->toBeFalse()
            ->and(Order::query()->whereNull('account_id')->exists())->toBeTrue() // consumidor final
            ->and(Product::query()->where('external_id', 'DM-ALG-001')->value('presentation'))->toBe('1.5 KG')
            ->and(Product::query()->where('external_id', 'DM-ALG-001')->value('cycle_days'))->toBe(25)
            ->and(Integration::query()->value('status'))->toBe('disabled')
            ->and(CustomRecord::query()->count())->toBeGreaterThan(0)
            ->and(Contact::query()->count())->toBe(Account::query()->count())
            ->and(AccountProductCycle::query()->count())->toBeGreaterThan(0);

        // Fictitious stock with a few products sold out, and the stock check on.
        $sold = Product::query()->whereIn('external_id', PurchaseDemoData::OUT_OF_STOCK)->pluck('id');
        expect(InventoryLevel::query()->count())->toBe(count(PurchaseDemoData::catalog()))
            ->and(InventoryLevel::query()->whereIn('product_id', $sold)->where('quantity', '>', 0)->exists())->toBeFalse()
            ->and(InventoryLevel::query()->whereNotIn('product_id', $sold)->where('quantity', '<=', 0)->exists())->toBeFalse()
            ->and(RepurchaseSettings::of(app(TenantContext::class)->getOrFail())->stockCheck)->toBeTrue()
            ->and(StockAlert::query()->whereNull('resolved_at')->whereNotIn('product_id', $sold)->exists())->toBeFalse();

        $reasons = CommunicationMessage::query()->pluck('status')->countBy();
        expect(($reasons['delivered'] ?? 0) + ($reasons['replied'] ?? 0) + ($reasons['sent'] ?? 0))->toBeGreaterThan(0);
        // Exactly the reminders of customers in a journey's control group are held back. How many
        // there are depends on database ids (and so on the tests that ran before), not on the demo.
        $journeys = CommunicationJourney::query()->get()->keyBy('id');
        CommunicationMessage::query()->whereNotNull('journey_id')->get()->each(function (CommunicationMessage $message) use ($journeys) {
            $journey = $journeys[$message->journey_id];
            expect($message->status === 'suppressed')->toBe(Holdout::inControl($journey, $message->account_id));
        });

        $groups = DB::table('analytics_journey_results')->pluck('group')->unique()->sort()->values()->all();
        // The analytics see a control group exactly when some reminder was held back.
        $held = CommunicationMessage::query()->where('status', 'suppressed')->exists();
        // A month for each month of history, counting every customer order. Not "orders in
        // every month": with 15 customers a month can have only walk-in sales, depending on
        // which accounts the control groups hold back (that depends on the ids).
        $months = DB::table('analytics_monthly_metrics');
        $firstMonth = (string) $months->min('month');
        expect($groups)->toBe($held ? ['control', 'treatment'] : ['treatment'])
            ->and($months->count())->toBeGreaterThanOrEqual(12)
            ->and((int) $months->sum('orders'))->toBe(Order::query()->where('status', 'completed')->whereNotNull('account_id')
            ->where('occurred_at', '>=', CarbonImmutable::parse($firstMonth, 'America/Bogota'))->where('occurred_at', '<', now())->count());

        return [Account::query()->count(), Order::query()->count(), CommunicationMessage::query()->count(), CustomRecord::query()->count()];
    });

    // Running it again updates the same records.
    $again = app(LoadPurchaseDemo::class)->handle(customers: 15);
    expect($again['created'])->toBeFalse()
        ->and(inDemo(fn () => [Account::query()->count(), Order::query()->count(), CommunicationMessage::query()->count(), CustomRecord::query()->count()]))->toBe($counts);
});

it('deletes only the demo tenant, with all its data and its owner', function () {
    $other = createTenant(['slug' => 'real']);
    app(LoadPurchaseDemo::class)->handle(customers: 15);

    Artisan::call('demo:purchases', ['--delete' => true]);

    expect(Tenant::query()->where('slug', LoadPurchaseDemo::SLUG)->exists())->toBeFalse()
        ->and(User::query()->where('email', LoadPurchaseDemo::OWNER_EMAIL)->exists())->toBeFalse()
        ->and(Tenant::query()->whereKey($other->id)->exists())->toBeTrue()
        ->and(app(TenantContext::class)->run($other, fn () => Order::query()->count()))->toBe(0);
    expect(fn () => Artisan::call('demo:purchases', ['--delete' => true]))->not->toThrow(Throwable::class);
});

it('never touches a real tenant that uses the demo slug', function () {
    createTenant(['slug' => LoadPurchaseDemo::SLUG]);

    expect(fn () => app(LoadPurchaseDemo::class)->handle(customers: 10))->toThrow(RuntimeException::class)
        ->and(fn () => app(DeletePurchaseDemo::class)->handle())->toThrow(RuntimeException::class)
        ->and(Tenant::query()->where('slug', LoadPurchaseDemo::SLUG)->exists())->toBeTrue();
});
