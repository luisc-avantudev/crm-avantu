<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Actions\CheckStockAlerts;
use App\Domain\Integrations\Http\Resources\StockAlertResource;
use App\Domain\Integrations\Models\StockAlert;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** @tags Recompra */
class StockAlertController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $filters = $request->validate(['status' => ['sometimes', 'in:open,resolved']]);
        $resolved = ($filters['status'] ?? 'open') === 'resolved';

        return StockAlertResource::collection(StockAlert::query()->with('product')
            ->when($resolved, fn ($query) => $query->whereNotNull('resolved_at')->orderByDesc('resolved_at'), fn ($query) => $query->whereNull('resolved_at')->orderByDesc('demand_accounts')->orderByDesc('demand_units'))
            ->limit(200)->get());
    }

    /** Checks stock now instead of waiting for the hourly run. */
    public function refresh(CheckStockAlerts $check): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);

        return response()->json(['data' => $check->handle()]);
    }
}
