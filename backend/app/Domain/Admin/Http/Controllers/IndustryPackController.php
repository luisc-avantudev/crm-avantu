<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Admin\Http\Resources\AdminTenantResource;
use App\Domain\IndustryPacks\Actions\ApplyIndustryPack;
use App\Domain\IndustryPacks\IndustryPacks;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Superadmin: industry packs (backend/packs) and applying one to a tenant.
 *
 * @tags Superadmin
 */
class IndustryPackController extends Controller
{
    /**
     * Available packs and what each one brings.
     *
     * @response array{data: list<array{key: string, name: string, description: string, requires_modules: list<string>, optional_modules: list<string>, recommended_plan: string, highlights: list<string>, counts: array<string, int>}>}
     */
    public function index(IndustryPacks $packs): JsonResponse
    {
        return response()->json(['data' => $packs->summaries()]);
    }

    /**
     * Apply a pack to an existing tenant. It only adds what the tenant does not have yet.
     *
     * @response array{data: AdminTenantResource, created: array<string, int>}
     */
    public function apply(Request $request, Tenant $tenant, ApplyIndustryPack $apply, IndustryPacks $packs): JsonResponse
    {
        $data = $request->validate(['industry_pack' => ['required', 'string', Rule::in($packs->keys())]]);
        $created = $apply->handle($tenant, $data['industry_pack']);

        return response()->json([
            'data' => new AdminTenantResource($tenant->refresh()->loadCount('users')->load('subscription')),
            'created' => $created,
        ]);
    }
}
