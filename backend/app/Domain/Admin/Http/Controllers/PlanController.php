<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Tenancy\Plans;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * @tags Superadmin
 */
class PlanController extends Controller
{
    /**
     * Available plans and optional modules.
     *
     * @response array{plans: list<string>, modules: list<string>, default: string}
     */
    public function index(Plans $plans): JsonResponse
    {
        return response()->json([
            'plans' => $plans->names(),
            'modules' => $plans->modules(),
            'default' => $plans->default(),
        ]);
    }
}
