<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\PriceListResource;
use App\Domain\Accounts\Models\PriceList;
use App\Domain\Accounts\Models\Product;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PriceListController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return PriceListResource::collection(PriceList::query()->with('items.product')->orderBy('name')->paginate(50));
    }

    public function store(Request $request): PriceListResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate($this->rules());
        $items = $data['items'] ?? [];
        unset($data['items']);
        $list = DB::transaction(function () use ($data, $items) {
            $list = PriceList::query()->create($data);
            $this->syncItems($list, $items);

            return $list;
        });

        return new PriceListResource($list->load('items.product'));
    }

    public function update(Request $request, int $priceList): PriceListResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $list = PriceList::query()->findOrFail($priceList);
        $data = $request->validate($this->rules($list));
        $items = $data['items'] ?? null;
        unset($data['items']);
        DB::transaction(function () use ($list, $data, $items) {
            $list->update($data);
            if ($items !== null) {
                $this->syncItems($list, $items);
            }
        });

        return new PriceListResource($list->refresh()->load('items.product'));
    }

    /** @param list<array{product_id: int, unit_price: numeric}> $items */
    private function syncItems(PriceList $list, array $items): void
    {
        $list->items()->delete();
        foreach ($items as $item) {
            Product::query()->findOrFail($item['product_id']);
            $list->items()->create($item);
        }
    }

    /** @return array<string, list<mixed>> */
    private function rules(?PriceList $list = null): array
    {
        $tenantId = app(TenantContext::class)->id();

        return [
            'key' => [$list ? 'sometimes' : 'required', 'string', 'max:80', Rule::unique('price_lists', 'key')->where('tenant_id', $tenantId)->ignore($list?->id)],
            'name' => [$list ? 'sometimes' : 'required', 'string', 'max:160'],
            'currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array', 'max:10000'],
            'items.*.product_id' => ['required_with:items', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
        ];
    }
}
