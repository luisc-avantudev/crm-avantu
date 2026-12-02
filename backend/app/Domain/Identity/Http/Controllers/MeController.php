<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\Http\Resources\MeResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * @tags Mi cuenta
 */
class MeController extends Controller
{
    /**
     * The signed-in user and their tenants.
     */
    public function show(Request $request): MeResource
    {
        return new MeResource($request->user());
    }
}
