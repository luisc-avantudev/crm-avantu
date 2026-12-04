<?php

namespace App\Domain\Insights\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Insights\Actions\BacktestProductCycles;
use App\Domain\Insights\Jobs\RecalculateAccountInsightsJob;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Insights\Models\AccountScore;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

class InsightsController extends Controller
{
    private function guard(): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
    }

    public function scores(Request $request)
    {
        $this->guard();

        return AccountScore::query()->with('account:id,name,type')->orderByDesc('priority')->paginate(min(100, max(1, (int) $request->integer('per_page', 25))));
    }

    public function cycles(Request $request)
    {
        $this->guard();
        $q = AccountProductCycle::query()->with(['account:id,name', 'product:id,name,sku']);
        if ($request->filled('account_id')) {
            $q->where('account_id', $request->integer('account_id'));
        }

return $q->orderBy('next_estimated_at')->paginate(min(100, max(1, (int) $request->integer('per_page', 25))));
    }

    public function backtest(BacktestProductCycles $backtest)
    {
        $this->guard();

        return response()->json(['data' => $backtest->handle()]);
    }

    public function recalculate()
    {
        $this->guard();
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        dispatch_sync(new RecalculateAccountInsightsJob(app(TenantContext::class)->getOrFail()->getKey()));

        return response()->json(['message' => 'Recálculo completado.']);
    }

    public function scoringRules(Request $request)
    {
        $this->guard();
        $tenant = app(TenantContext::class)->getOrFail();
        if ($request->isMethod('get')) {
            return response()->json(['data' => $tenant->settings['scoring_rules'] ?? ['priority_weights' => ['churn_risk' => 0.5, 'second_purchase_probability' => 0.3, 'promo_sensitivity' => 0.2], 'churn_risk_cycles' => 1, 'second_purchase_prior' => 0]]);
        } Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate(['priority_weights' => ['required', 'array:churn_risk,second_purchase_probability,promo_sensitivity'], 'priority_weights.churn_risk' => ['required', 'numeric', 'min:0', 'max:1'], 'priority_weights.second_purchase_probability' => ['required', 'numeric', 'min:0', 'max:1'], 'priority_weights.promo_sensitivity' => ['required', 'numeric', 'min:0', 'max:1'], 'churn_risk_cycles' => ['required', 'numeric', 'min:0.1', 'max:20'], 'second_purchase_prior' => ['required', 'numeric', 'min:0', 'max:100']]);
        if (abs(array_sum($data['priority_weights']) - 1) > 0.001) {
            throw ValidationException::withMessages(['priority_weights' => 'Los pesos deben sumar 1.']);
        } $settings = $tenant->settings ?? [];
        $settings['scoring_rules'] = $data;
        $tenant->settings = $settings;
        $tenant->save();

        return response()->json(['data' => $data]);
    }
}
