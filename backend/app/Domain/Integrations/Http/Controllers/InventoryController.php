<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Actions\SyncInventory;
use App\Domain\Integrations\Http\Requests\SyncInventoryRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** @tags Integraciones */
class InventoryController extends Controller
{
    /** Stock levels pushed by the source system (snapshot connector). */
    public function sync(SyncInventoryRequest $request, SyncInventory $sync): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validated();

        return response()->json(['meta' => $sync->handle($data['source'], $data['items'])]);
    }
}
