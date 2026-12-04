<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\OrderResource;
use App\Domain\Accounts\Models\Order;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $orders = Order::query()
            ->with(['account', 'items'])
            ->when($request->filled('account_id'), fn ($query) => $query->where('account_id', $request->integer('account_id')))
            ->when($request->filled('channel'), fn ($query) => $query->where('channel', $request->string('channel')))
            ->when($request->filled('from'), fn ($query) => $query->where('occurred_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->where('occurred_at', '<=', $request->date('to')))
            ->orderByDesc('occurred_at')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return OrderResource::collection($orders);
    }

    public function show(int $order): OrderResource
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return new OrderResource(Order::query()->with(['account', 'items.product'])->findOrFail($order));
    }
}
