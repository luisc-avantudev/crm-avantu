<?php

namespace App\Domain\Repurchase\Http\Controllers;

use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Domain\Repurchase\Actions\BuildRepurchaseLink;
use App\Domain\Repurchase\Http\Concerns\GuardsRepurchase;
use App\Domain\Repurchase\Http\Requests\StoreRepurchaseLinkRequest;
use App\Domain\Repurchase\Models\RepurchaseLink;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

/** @tags Recompra */
class RepurchaseLinkController extends Controller
{
    use GuardsRepurchase;

    public function index(int $account): JsonResponse
    {
        $this->guard();
        $record = Account::query()->findOrFail($account);

        return response()->json(['data' => RepurchaseLink::query()->where('account_id', $record->id)->orderByDesc('id')->limit(20)->get()
            ->map(fn (RepurchaseLink $link) => $this->present($link))]);
    }

    /** A link an advisor can paste in a chat or call note. */
    public function store(StoreRepurchaseLinkRequest $request, int $account, BuildRepurchaseLink $links): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = Account::query()->findOrFail($account);
        $data = $request->validated();
        $link = $links->create($record->id, $data['mode'], $data['product_id'] ?? null, $data['contact_id'] ?? null);
        if ($link === null) {
            throw ValidationException::withMessages(['mode' => 'No se pudo armar el enlace: revisa la URL del carrito en los ajustes de recompra y que la cuenta tenga compras.']);
        }

        return response()->json(['data' => $this->present($link)], 201);
    }

    /** @return array<string, mixed> */
    private function present(RepurchaseLink $link): array
    {
        return [
            'id' => $link->id, 'mode' => $link->mode, 'url' => BuildRepurchaseLink::publicUrl($link), 'target_url' => $link->target_url,
            'items' => $link->items, 'clicks' => $link->clicks, 'message_id' => $link->message_id,
            'last_clicked_at' => $link->last_clicked_at?->toIso8601String(), 'expires_at' => $link->expires_at?->toIso8601String(), 'created_at' => $link->created_at?->toIso8601String(),
        ];
    }
}
