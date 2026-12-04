<?php

namespace App\Domain\Integrations\Http\Controllers\PublicApi;

use App\Domain\Accounts\Models\Account;
use App\Domain\Integrations\Http\Resources\StockAlertResource;
use App\Domain\Integrations\Models\StockAlert;
use App\Domain\Repurchase\Actions\BuildRepurchaseLink;
use App\Domain\Repurchase\Actions\NextBestActions;
use App\Domain\Repurchase\Http\Requests\StoreRepurchaseLinkRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

/**
 * Repurchase intelligence for other systems (a POS screen, a chatbot, the store).
 * Requires the tenant's B2C module.
 *
 * @tags API pública v1
 */
class PublicRepurchaseController extends Controller
{
    public function nextBestActions(int $account, NextBestActions $actions): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);

        return response()->json(['data' => $actions->forAccount(Account::query()->findOrFail($account)->id)]);
    }

    public function stockAlerts(): AnonymousResourceCollection
    {
        abort_unless(Feature::active('b2c'), 404);

        return StockAlertResource::collection(StockAlert::query()->with('product')->whereNull('resolved_at')->orderByDesc('demand_accounts')->limit(200)->get());
    }

    public function repurchaseLink(StoreRepurchaseLinkRequest $request, int $account, BuildRepurchaseLink $links): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        $record = Account::query()->findOrFail($account);
        $data = $request->validated();
        $link = $links->create($record->id, $data['mode'], $data['product_id'] ?? null);
        if ($link === null) {
            throw ValidationException::withMessages(['mode' => 'No se pudo armar el enlace: revisa la URL del carrito en los ajustes de recompra y que la cuenta tenga compras.']);
        }

        return response()->json(['data' => ['url' => BuildRepurchaseLink::publicUrl($link), 'target_url' => $link->target_url, 'items' => $link->items, 'expires_at' => $link->expires_at?->toIso8601String()]], 201);
    }
}
