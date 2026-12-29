<?php

namespace App\Domain\Insights\Http\Controllers;

use App\Domain\Accounts\Models\Product;
use App\Domain\Identity\Permissions;
use App\Domain\Insights\Actions\BacktestProductCycles;
use App\Domain\Insights\Actions\RecalculateAccountInsights;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Insights\Models\AccountScore;
use App\Domain\Insights\Support\CycleSettings;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

/**
 * Purchase intelligence (B2C): cycles per account and product, scores and the rules behind them.
 *
 * @tags Inteligencia de compra
 */
class InsightsController extends Controller
{
    private const DEFAULT_RULES = [
        'priority_weights' => ['churn_risk' => 0.5, 'second_purchase_probability' => 0.3, 'promo_sensitivity' => 0.2],
        'churn_risk_cycles' => 1,
        'second_purchase_prior' => 0,
    ];

    /** @return LengthAwarePaginator<int, AccountScore> */
    public function scores(Request $request): LengthAwarePaginator
    {
        $this->guard();

        return AccountScore::query()->with('account:id,name,type')->orderByDesc('priority')->orderBy('account_id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));
    }

    /**
     * Cycles per account and product. Filters: account_id, search (account,
     * product or SKU), pattern, source (history | product_default |
     * category_default), discarded (average below the minimum), due (overdue | next_30) and changed (brand, presentation or substitute).
     * Order: upcoming first (nearest first), then overdue (most recent first).
     *
     * @return LengthAwarePaginator<int, AccountProductCycle>
     */
    public function cycles(Request $request): LengthAwarePaginator
    {
        $this->guard();

        return AccountProductCycle::query()->with(['account:id,name', 'product:id,name,sku'])
            ->when($request->filled('account_id'), fn ($query) => $query->where('account_id', $request->integer('account_id')))
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = '%'.$request->string('search').'%';
                $query->where(fn ($query) => $query
                    ->whereHas('account', fn ($account) => $account->whereLike('name', $term))
                    ->orWhereHas('product', fn ($product) => $product->whereLike('name', $term)->orWhereLike('sku', $term)));
            })
            ->when(in_array($request->query('pattern'), ['regular', 'irregular', 'insufficient_data'], true), fn ($query) => $query->where('pattern', $request->query('pattern')))
            ->when(in_array($request->query('source'), ['history', 'product_default', 'category_default'], true), fn ($query) => $query->where('cycle_source', $request->query('source')))
            ->when($request->boolean('discarded'), fn ($query) => $query->where('average_discarded', true))
            ->when($request->query('due') === 'overdue', fn ($query) => $query->where('next_estimated_at', '<', now()))
            ->when($request->query('due') === 'next_30', fn ($query) => $query->whereBetween('next_estimated_at', [now(), now()->addDays(30)]))
            ->when($request->boolean('changed'), fn ($query) => $query->where(fn ($query) => $query
                ->where('brand_changed', true)->orWhere('presentation_changed', true)->orWhere('substitute_changed', true)))
            // Upcoming purchases first (nearest to today), then the overdue ones
            // (most recently overdue first), then those without an estimate.
            ->orderByRaw('CASE WHEN next_estimated_at IS NULL THEN 2 WHEN next_estimated_at < now() THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN next_estimated_at >= now() THEN next_estimated_at END ASC')
            ->orderByDesc('next_estimated_at')
            ->orderBy('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));
    }

    /** How far the estimated next purchase was from the real one, over the purchase history. */
    public function backtest(BacktestProductCycles $backtest): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $backtest->handle()]);
    }

    /** Recalculates now (it also runs every night at 02:00). */
    public function recalculate(RecalculateAccountInsights $recalculate): JsonResponse
    {
        $this->guard(manage: true);
        $recalculate->handle();

        return response()->json(['message' => 'Recálculo completado.']);
    }

    public function scoringRules(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard();
        $tenant = $context->getOrFail();
        if ($request->isMethod('get')) {
            return response()->json(['data' => $tenant->settings['scoring_rules'] ?? self::DEFAULT_RULES]);
        }
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate([
            'priority_weights' => ['required', 'array:churn_risk,second_purchase_probability,promo_sensitivity'],
            'priority_weights.churn_risk' => ['required', 'numeric', 'min:0', 'max:1'],
            'priority_weights.second_purchase_probability' => ['required', 'numeric', 'min:0', 'max:1'],
            'priority_weights.promo_sensitivity' => ['required', 'numeric', 'min:0', 'max:1'],
            'churn_risk_cycles' => ['required', 'numeric', 'min:0.1', 'max:20'],
            'second_purchase_prior' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        if (abs(array_sum($data['priority_weights']) - 1) > 0.001) {
            throw ValidationException::withMessages(['priority_weights' => 'Los pesos deben sumar 1.']);
        }
        $tenant->settings = [...($tenant->settings ?? []), 'scoring_rules' => $data];
        $tenant->save();

        return response()->json(['data' => $data]);
    }

    /** Minimum cycle and default cycles per category, with every category of the catalog. */
    public function cycleSettings(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $this->presentCycleSettings(CycleSettings::of($context->getOrFail()))]);
    }

    /** Replaces the minimum and all category cycles. Takes effect on the next recalculation. */
    public function updateCycleSettings(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'minimum_days' => ['required', 'integer', 'min:0', 'max:365'],
            'categories' => ['present', 'array', 'max:'.CycleSettings::MAX_CATEGORIES],
            'categories.*.path' => ['required', 'string', 'max:500'],
            'categories.*.cycle_days' => ['nullable', 'integer', 'min:1', 'max:'.CycleSettings::MAX_DAYS],
            'categories.*.reminder_days' => ['nullable', 'integer', 'min:0', 'max:'.CycleSettings::MAX_DAYS],
            'categories.*.minimum_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        foreach ($data['categories'] as $index => $row) {
            if (isset($row['cycle_days'], $row['reminder_days']) && $row['reminder_days'] >= $row['cycle_days']) {
                throw ValidationException::withMessages(["categories.{$index}.reminder_days" => "{$row['path']}: el aviso debe ser de menos días que el ciclo."]);
            }
        }
        $settings = CycleSettings::fromArray($data);
        $tenant = $context->getOrFail();
        $tenant->settings = [...($tenant->settings ?? []), CycleSettings::SECTION => $settings->toArray()];
        $tenant->save();

        return response()->json(['data' => $this->presentCycleSettings($settings)]);
    }

    /**
     * Every category and subcategory of the catalog with its rule, plus the
     * rules of categories that are no longer in the catalog.
     *
     * @return array{minimum_days: int, categories: list<array{path: string, name: string, level: int, products: int, cycle_days: int|null, reminder_days: int|null, minimum_days: int|null}>}
     */
    private function presentCycleSettings(CycleSettings $settings): array
    {
        $rows = [];
        $add = function (string $path, int $products) use (&$rows): void {
            $parts = explode(CycleSettings::SEPARATOR, $path);
            foreach (array_keys($parts) as $depth) {
                $current = implode(CycleSettings::SEPARATOR, array_slice($parts, 0, $depth + 1));
                $key = mb_strtolower($current);
                $rows[$key] ??= ['path' => $current, 'name' => $parts[$depth], 'level' => $depth + 1, 'products' => 0, 'cycle_days' => null, 'reminder_days' => null, 'minimum_days' => null];
                $rows[$key]['products'] += $products;
            }
        };
        $catalog = Product::query()->toBase()
            ->selectRaw("COALESCE(NULLIF(attributes->>'category_path', ''), category) AS path, count(*) AS products")
            ->whereRaw("COALESCE(NULLIF(attributes->>'category_path', ''), category, '') <> ''")
            ->groupBy('path')->get();
        foreach ($catalog as $row) {
            $add((string) $row->path, (int) $row->products);
        }
        foreach ($settings->categories as $rule) {
            $add($rule['path'], 0);
            $key = mb_strtolower($rule['path']);
            $rows[$key] = [...$rows[$key], 'cycle_days' => $rule['cycle_days'], 'reminder_days' => $rule['reminder_days'], 'minimum_days' => $rule['minimum_days']];
        }
        // By segments, so each subcategory follows its parent.
        $sortKey = fn (string $path): string => str_replace(CycleSettings::SEPARATOR, "\0", $path);
        uksort($rows, fn (string $a, string $b): int => strcmp($sortKey($a), $sortKey($b)));

        return ['minimum_days' => $settings->minimumDays, 'categories' => array_values($rows)];
    }

    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }
}
