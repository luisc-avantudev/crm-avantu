<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\ProductResource;
use App\Domain\Accounts\Models\Product;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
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
            ->orderBy('name')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return ProductResource::collection($products);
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

    public function sync(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate([
            'source' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_.-]+$/'],
            'products' => ['required', 'array', 'min:1', 'max:1000'],
            'products.*.external_id' => ['required', 'string', 'max:160'],
            'products.*.sku' => ['sometimes', 'nullable', 'string', 'max:120'],
            'products.*.name' => ['required', 'string', 'max:255'],
            'products.*.category' => ['sometimes', 'nullable', 'string', 'max:160'],
            'products.*.brand' => ['sometimes', 'nullable', 'string', 'max:160'],
            'products.*.presentation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'products.*.recurrence_type' => ['sometimes', Rule::in(['consumption', 'replenishment', 'periodic_administration', 'follow_up', 'occasional'])],
            'products.*.cycle_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'products.*.reminder_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'products.*.substitute_group' => ['sometimes', 'nullable', 'string', 'max:120'],
            'products.*.is_active' => ['sometimes', 'boolean'],
            'products.*.attributes' => ['sometimes', 'array'],
        ]);
        $created = 0;
        $updated = 0;
        $records = DB::transaction(function () use ($data, &$created, &$updated) {
            foreach ($data['products'] as $row) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [app(TenantContext::class)->id().':product:'.$data['source'].':'.$row['external_id']]);
                $product = Product::query()->where('source', $data['source'])->where('external_id', $row['external_id'])->first();
                if ($product === null) {
                    Product::query()->create(['source' => $data['source'], ...$row]);
                    $created++;
                } else {
                    $product->update($row);
                    $updated++;
                }
            }

            return Product::query()->where('source', $data['source'])->whereIn('external_id', array_column($data['products'], 'external_id'))->get();
        });

        return response()->json(['data' => ProductResource::collection($records), 'meta' => compact('created', 'updated')]);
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
