<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\IngestOrders;
use App\Domain\Accounts\Http\Requests\SyncOrdersRequest;
use App\Domain\Accounts\Http\Resources\OrderResource;
use App\Domain\Accounts\Models\Order;
use App\Domain\Identity\Permissions;
use App\Domain\Insights\Jobs\RecalculateAccountInsightsJob;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** @tags Ingesta de transacciones */
class OrderIngestionController extends Controller
{
    public function __invoke(SyncOrdersRequest $request, IngestOrders $ingestion): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validated();
        $result = $ingestion->handle($data['source'], $data['orders']);
        if ($result['account_ids'] !== []) {
            dispatch(new RecalculateAccountInsightsJob((int) app(TenantContext::class)->id(), $result['account_ids']));
        }
        unset($result['account_ids']);
        $keys = array_column($data['orders'], 'external_id');
        $records = Order::query()->with(['account', 'items'])->where('source', $data['source'])->whereIn('external_id', $keys)->orderByDesc('occurred_at')->get();

        return response()->json(['data' => OrderResource::collection($records), 'meta' => $result], 200);
    }
}
