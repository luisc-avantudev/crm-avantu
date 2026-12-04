<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Actions\CreateReservation;
use App\Domain\Integrations\Http\Resources\StockReservationResource;
use App\Domain\Integrations\Models\StockReservation;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** @tags Recompra */
class ReservationController extends Controller
{
    public function index(int $account): AnonymousResourceCollection
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $record = Account::query()->findOrFail($account);

        return StockReservationResource::collection(StockReservation::query()->with('product')->where('account_id', $record->id)->orderByDesc('created_at')->limit(50)->get());
    }

    public function store(Request $request, int $account, CreateReservation $reserve): StockReservationResource
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = Account::query()->findOrFail($account);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'store' => ['sometimes', 'nullable', 'string', 'max:120'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);
        $product = Product::query()->whereKey((int) $data['product_id'])->firstOrFail();

        return new StockReservationResource($reserve->handle($record, $product, (float) $data['quantity'], $data['store'] ?? null, (int) ($data['days'] ?? 3), $request->user()?->getAuthIdentifier())->load('product'));
    }
}
