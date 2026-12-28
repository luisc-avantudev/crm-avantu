<?php

namespace App\Domain\Loyalty\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Http\Concerns\GuardsLoyalty;
use App\Domain\Loyalty\Http\Requests\LoyaltySettingsRequest;
use App\Domain\Loyalty\Http\Requests\RewardRequest;
use App\Domain\Loyalty\Http\Resources\LoyaltyMovementResource;
use App\Domain\Loyalty\Http\Resources\LoyaltyRewardResource;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Points of the whole company: every movement, the rewards and the rule.
 *
 * @tags Puntos
 */
class LoyaltyController extends Controller
{
    use GuardsLoyalty;

    public function movements(Request $request): AnonymousResourceCollection
    {
        $this->guard(Permissions::ACCOUNTS_VIEW);
        $movements = LoyaltyMovement::query()->with(['account', 'actor'])
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')))
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return LoyaltyMovementResource::collection($movements)->additional(['summary' => [
            'earned' => (int) LoyaltyMovement::query()->where('type', LoyaltyMovement::EARN)->sum('points'),
            'redeemed' => -(int) LoyaltyMovement::query()->where('type', LoyaltyMovement::REDEEM)->sum('points'),
            /** Points customers can still redeem. */
            'balance' => (int) LoyaltyMovement::query()->sum('points'),
        ]]);
    }

    public function rewards(): AnonymousResourceCollection
    {
        $this->guard(Permissions::ACCOUNTS_VIEW);

        return LoyaltyRewardResource::collection(LoyaltyReward::query()->orderByDesc('is_active')->orderBy('points')->orderBy('name')->get());
    }

    public function storeReward(RewardRequest $request): JsonResponse
    {
        return (new LoyaltyRewardResource(LoyaltyReward::query()->create($request->validated())))->response()->setStatusCode(201);
    }

    public function updateReward(RewardRequest $request, int $reward): LoyaltyRewardResource
    {
        $record = LoyaltyReward::query()->findOrFail($reward);
        $record->update($request->validated());

        return new LoyaltyRewardResource($record);
    }

    public function settings(TenantContext $context): JsonResponse
    {
        $this->guard(Permissions::ACCOUNTS_VIEW);
        $tenant = $context->getOrFail();

        return response()->json(['data' => $this->present($tenant, LoyaltySettings::of($tenant))]);
    }

    public function updateSettings(LoyaltySettingsRequest $request, TenantContext $context): JsonResponse
    {
        $tenant = $context->getOrFail();
        $settings = LoyaltySettings::of($tenant)->with($request->validated());
        $settings->save($tenant);

        return response()->json(['data' => $this->present($tenant, $settings)]);
    }

    /** Creates the webhook's token, or replaces it: the previous one stops working at once. */
    public function rotateWebhookToken(TenantContext $context): JsonResponse
    {
        $this->guard(Permissions::SETTINGS_MANAGE);
        $tenant = $context->getOrFail();
        $settings = LoyaltySettings::of($tenant)->with(['webhook_token' => 'es_'.Str::random(40)]);
        $settings->save($tenant);

        return response()->json(['data' => $this->present($tenant, $settings)]);
    }

    /** @return array<string, mixed> */
    private function present(Tenant $tenant, LoyaltySettings $settings): array
    {
        return [
            'amount_per_point' => $settings->amountPerPoint,
            'min_redeem_points' => $settings->minRedeemPoints,
            'webhook_url' => url('/api/webhooks/esuite/'.$tenant->slug),
            /** Only for who manages settings. */
            'webhook_token' => Gate::allows(Permissions::SETTINGS_MANAGE) ? $settings->webhookToken : null,
        ];
    }
}
