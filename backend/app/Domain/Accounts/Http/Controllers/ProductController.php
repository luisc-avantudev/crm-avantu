<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\SyncProducts;
use App\Domain\Accounts\Http\Requests\SyncProductsRequest;
use App\Domain\Accounts\Http\Resources\ProductResource;
use App\Domain\Accounts\Models\Product;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $products = Product::query()
            ->when($request->filled('search'), fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('name', '%'.$request->string('search').'%')
                ->orWhereLike('sku', '%'.$request->string('search').'%')))
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->string('category')))
            ->when($request->filled('brand'), fn ($query) => $query->where('brand', $request->string('brand')))
            ->when($request->filled('recurrence_type'), fn ($query) => $query->where('recurrence_type', $request->string('recurrence_type')))
            ->when($request->query('cycle') === 'with', fn ($query) => $query->whereNotNull('cycle_days'))
            ->when($request->query('cycle') === 'without', fn ($query) => $query->whereNull('cycle_days'))
            ->when($request->query('status') === 'active', fn ($query) => $query->where('is_active', true))
            ->when($request->query('status') === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('name')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return ProductResource::collection($products);
    }

    /**
     * Distinct categories and brands of the catalog, for the list filters.
     */
    public function facets(): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $distinct = fn (string $column): array => Product::query()->whereNotNull($column)->where($column, '<>', '')
            ->distinct()->orderBy($column)->pluck($column)->all();

        return response()->json(['data' => ['categories' => $distinct('category'), 'brands' => $distinct('brand')]]);
    }

    public function store(Request $request): ProductResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate($this->rules());
        $data['source'] = 'manual';

        return new ProductResource(Product::query()->create($data));
    }

    public function update(Request $request, int $product): ProductResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = Product::query()->findOrFail($product);
        $data = $request->validate($this->rules($record));
        unset($data['source'], $data['external_id']);
        $record->update($data);

        return new ProductResource($record->refresh());
    }

    public function destroy(int $product): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        Product::query()->findOrFail($product)->delete();

        return response()->noContent();
    }

    public function sync(SyncProductsRequest $request, SyncProducts $sync): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validated();
        $result = $sync->handle($data['source'], $data['products']);

        return response()->json(['data' => ProductResource::collection($result['records']), 'meta' => ['created' => $result['created'], 'updated' => $result['updated']]]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(?Product $record = null): array
    {
        return [
            'sku' => ['sometimes', 'nullable', 'string', 'max:120', Rule::unique('products', 'sku')->where('tenant_id', app(TenantContext::class)->id())->ignore($record?->id)],
            'name' => [$record ? 'sometimes' : 'required', 'string', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:160'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:160'],
            'presentation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'recurrence_type' => ['sometimes', Rule::in(['consumption', 'replenishment', 'periodic_administration', 'follow_up', 'occasional'])],
            'cycle_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'reminder_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'substitute_group' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'attributes' => ['sometimes', 'array'],
        ];
    }
}
