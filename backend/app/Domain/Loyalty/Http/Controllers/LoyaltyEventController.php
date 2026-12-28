<?php

namespace App\Domain\Loyalty\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Actions\ProcessInvoiceEvent;
use App\Domain\Loyalty\Http\Concerns\GuardsLoyalty;
use App\Domain\Loyalty\Http\Resources\LoyaltyEventResource;
use App\Domain\Loyalty\Models\LoyaltyEvent;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * What eSuite sent and what happened with it. Bodies carry customers' data, so
 * only who manages settings sees them.
 *
 * @tags Puntos
 */
class LoyaltyEventController extends Controller
{
    use GuardsLoyalty;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->guard(Permissions::SETTINGS_MANAGE);

        return LoyaltyEventResource::collection(LoyaltyEvent::query()->with('movements.account')
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->orderByDesc('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25)))));
    }

    /** Reads the stored body again, for example after creating the missing account. */
    public function retry(int $event, ProcessInvoiceEvent $process): LoyaltyEventResource
    {
        $this->guard(Permissions::SETTINGS_MANAGE);
        $record = LoyaltyEvent::query()->findOrFail($event);
        abort_unless($record->canRetry(), 409, 'Este evento ya se procesó.');

        return new LoyaltyEventResource($process->handle($record)->load('movements.account'));
    }
}
