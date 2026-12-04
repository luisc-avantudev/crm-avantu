<?php

namespace App\Domain\Repurchase\Http\Controllers;

use App\Domain\Accounts\Models\Account;
use App\Domain\Repurchase\Actions\NextBestActions;
use App\Domain\Repurchase\Actions\SuggestCrossSell;
use App\Domain\Repurchase\Http\Concerns\GuardsRepurchase;
use App\Domain\Repurchase\Http\Requests\UpdateNextBestActionRulesRequest;
use App\Domain\Repurchase\Support\NextBestActionSettings;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Laravel\Pennant\Feature;

/** @tags Recompra */
class NextBestActionController extends Controller
{
    use GuardsRepurchase;

    public function forAccount(int $account, NextBestActions $actions, SuggestCrossSell $crossSell): JsonResponse
    {
        $this->guard();
        $record = Account::query()->findOrFail($account);

        return response()->json(['data' => $actions->forAccount($record->id), 'cross_sell' => $crossSell->forAccount($record->id, 5)]);
    }

    public function rules(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => NextBestActionSettings::rules($context->getOrFail()), 'signals' => NextBestActionSettings::SIGNALS, 'defaults' => NextBestActionSettings::DEFAULTS]);
    }

    public function updateRules(UpdateNextBestActionRulesRequest $request, TenantContext $context): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        $rules = array_values(array_map(NextBestActionSettings::normalize(...), $request->validated('rules')));
        $tenant = $context->getOrFail();
        $tenant->settings = [...($tenant->settings ?? []), 'next_best_action' => ['rules' => $rules]];
        $tenant->save();

        return response()->json(['data' => $rules]);
    }
}
