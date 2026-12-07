<?php

namespace App\Domain\Sales\Http\Controllers\PublicApi;

use App\Domain\Sales\Actions\CaptureLead;
use App\Domain\Sales\Http\Requests\PublicLeadRequest;
use App\Domain\Sales\Http\Resources\LeadResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Laravel\Pennant\Feature;

/**
 * Lead capture for other systems (landing pages, marketing tools) with a
 * tenant API key. With external_id the call is idempotent.
 *
 * @tags API pública v1
 */
class PublicLeadController extends Controller
{
    public function store(PublicLeadRequest $request, CaptureLead $capture): JsonResponse
    {
        abort_unless(Feature::active('b2b'), 404);
        $result = $capture->handle('api', $request->validated());

        return (new LeadResource($result['lead']->load(['owner:id,name', 'account:id,name'])))->response()->setStatusCode($result['created'] ? 201 : 200);
    }
}
