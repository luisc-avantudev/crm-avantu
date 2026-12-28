<?php

namespace App\Domain\Loyalty\Http\Controllers;

use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Actions\RecordPoints;
use App\Domain\Loyalty\Http\Concerns\GuardsLoyalty;
use App\Domain\Loyalty\Http\Requests\RecordPointsRequest;
use App\Domain\Loyalty\Http\Resources\LoyaltyMovementResource;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Points of an account: balance, history and movements typed by hand.
 *
 * @tags Puntos
 */
class AccountPointsController extends Controller
{
    use GuardsLoyalty;

    public function index(Request $request, int $account, TenantContext $context): AnonymousResourceCollection
    {
        $this->guard(Permissions::ACCOUNTS_VIEW);
        $record = Account::query()->findOrFail($account);
        $settings = LoyaltySettings::of($context->getOrFail());
        $movements = LoyaltyMovement::query()->with('actor')->where('account_id', $record->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return LoyaltyMovementResource::collection($movements)->additional([
            'balance' => LoyaltyMovement::balanceOf($record->id),
            'rule' => ['amount_per_point' => $settings->amountPerPoint, 'min_redeem_points' => $settings->minRedeemPoints],
        ]);
    }

    public function store(RecordPointsRequest $request, int $account, RecordPoints $record): JsonResponse
    {
        $owner = Account::query()->findOrFail($account);
        $data = $request->validated();
        $reward = isset($data['reward_id']) ? LoyaltyReward::query()->findOrFail((int) $data['reward_id']) : null;
        $movement = $record->handle($owner, $data['type'], $reward !== null ? $reward->points : (int) $data['points'], [
            'invoice_number' => $data['invoice_number'] ?? null,
            'purchase_amount' => $data['purchase_amount'] ?? null,
            'reward_id' => $reward?->id,
            'reward_name' => $reward?->name,
            'actor_id' => $request->user()?->id,
            'note' => $data['note'] ?? null,
        ]);

        return response()->json(['data' => new LoyaltyMovementResource($movement->load('actor')), 'balance' => LoyaltyMovement::balanceOf($owner->id)], 201);
    }
}
