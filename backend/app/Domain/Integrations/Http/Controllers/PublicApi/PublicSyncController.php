<?php

namespace App\Domain\Integrations\Http\Controllers\PublicApi;

use App\Domain\Accounts\Actions\IngestOrders;
use App\Domain\Accounts\Actions\SyncProducts;
use App\Domain\Accounts\Http\Requests\SyncOrdersRequest;
use App\Domain\Accounts\Http\Requests\SyncProductsRequest;
use App\Domain\Insights\Jobs\RecalculateAccountInsightsJob;
use App\Domain\Integrations\Actions\SyncInventory;
use App\Domain\Integrations\Http\Requests\SyncInventoryRequest;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The same idempotent sync contracts as /api/integrations/*, for systems
 * that authenticate with an API key (docs/integrations/order-ingestion.md).
 *
 * @tags API pública v1
 */
class PublicSyncController extends Controller
{
    public function products(SyncProductsRequest $request, SyncProducts $sync): JsonResponse
    {
        $data = $request->validated();
        $result = $sync->handle($data['source'], $data['products']);

        return response()->json(['meta' => ['created' => $result['created'], 'updated' => $result['updated']]]);
    }

    public function orders(SyncOrdersRequest $request, IngestOrders $ingestion, TenantContext $context): JsonResponse
    {
        $data = $request->validated();
        $result = $ingestion->handle($data['source'], $data['orders']);
        if ($result['account_ids'] !== []) {
            dispatch(new RecalculateAccountInsightsJob((int) $context->id(), $result['account_ids']));
        }
        unset($result['account_ids']);

        return response()->json(['meta' => $result]);
    }

    public function inventory(SyncInventoryRequest $request, SyncInventory $sync): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['meta' => $sync->handle($data['source'], $data['items'])]);
    }
}
