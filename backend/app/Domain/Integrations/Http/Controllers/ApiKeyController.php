<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Http\Requests\StoreApiKeyRequest;
use App\Domain\Integrations\Http\Resources\ApiKeyResource;
use App\Domain\Integrations\Models\ApiKey;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Keys for the public API (/api/v1). The plain key is returned once, on creation.
 *
 * @tags API pública
 */
class ApiKeyController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return ApiKeyResource::collection(ApiKey::query()->orderByRaw('revoked_at IS NOT NULL')->orderByDesc('created_at')->get());
    }

    public function store(StoreApiKeyRequest $request): JsonResponse
    {
        $data = $request->validated();
        $generated = ApiKey::generate();
        $key = ApiKey::query()->create([
            'name' => $data['name'], 'prefix' => $generated['prefix'], 'token_hash' => $generated['hash'],
            'abilities' => array_values(array_unique($data['abilities'])), 'expires_at' => $data['expires_at'] ?? null,
            'created_by' => $request->user()?->getAuthIdentifier(),
        ]);

        return response()->json(['data' => (new ApiKeyResource($key))->toArray($request), 'plain_key' => $generated['plain']], 201);
    }

    public function destroy(int $key): Response
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        ApiKey::query()->whereKey($key)->whereNull('revoked_at')->firstOrFail()->update(['revoked_at' => now()]);

        return response()->noContent();
    }
}
