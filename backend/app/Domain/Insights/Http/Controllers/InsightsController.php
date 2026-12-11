<?php

namespace App\Domain\Insights\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Insights\Actions\BacktestProductCycles;
use App\Domain\Insights\Actions\RecalculateAccountInsights;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Insights\Models\AccountScore;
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
     * product or SKU), pattern, source (history | product_default), due
     * (overdue | next_30) and changed (brand, presentation or substitute).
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
            ->when(in_array($request->query('source'), ['history', 'product_default'], true), fn ($query) => $query->where('cycle_source', $request->query('source')))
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

    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }
}
