<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Admin\Http\Requests\StoreTenantRequest;
use App\Domain\Admin\Http\Requests\UpdateTenantRequest;
use App\Domain\Admin\Http\Resources\AdminTenantResource;
use App\Domain\Billing\Actions\ChangeSubscriptionPlan;
use App\Domain\Tenancy\Actions\CreateTenant;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin: tenant management.
 *
 * @tags Superadmin
 */
class TenantAdminController extends Controller
{
    /**
     * List tenants.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $tenants = Tenant::query()
            ->withCount('users')
            ->with('subscription')
            ->when($request->string('search')->trim()->toString(), fn ($query, string $search) => $query->where(
                fn ($query) => $query->whereLike('name', "%{$search}%")->orWhereLike('slug', "%{$search}%")
            ))
            ->orderBy('name')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return AdminTenantResource::collection($tenants);
    }

    /**
     * Create a tenant with its default roles and its owner.
     */
    public function store(StoreTenantRequest $request, CreateTenant $createTenant): JsonResponse
    {
        $tenant = DB::transaction(function () use ($request, $createTenant) {
            $email = Str::lower($request->string('owner_email')->toString());
            $owner = User::query()->where('email', $email)->first();

            if ($owner === null) {
                if (! $request->filled('owner_name') || ! $request->filled('owner_password')) {
                    throw ValidationException::withMessages(['owner_name' => __('tenancy.new_user_requires_name_and_password')]);
                }

                $owner = User::query()->create([
                    'email' => $email,
                    'name' => $request->string('owner_name')->toString(),
                    'password' => $request->string('owner_password')->toString(),
                ]);
            }

            /** @var array{slug: string, name: string, plan: string} $attributes */
            $attributes = Arr::only($request->validated(), ['slug', 'name', 'plan', 'status', 'currency', 'timezone', 'locale', 'allowed_email_domains']);

            return $createTenant->handle(
                $attributes,
                $owner,
                $request->filled('industry_pack') ? $request->string('industry_pack')->toString() : null,
                $request->string('billing_cycle', 'monthly')->toString(),
            );
        });

        return (new AdminTenantResource($tenant->loadCount('users')->load('subscription')))->response()->setStatusCode(201);
    }

    /**
     * Show a tenant.
     */
    public function show(Tenant $tenant): AdminTenantResource
    {
        return new AdminTenantResource($tenant->loadCount('users')->load('subscription'));
    }

    /**
     * Update a tenant: plan, status (suspend/reactivate), limits, modules, regional settings,
     * allowed email domains (members with another domain lose access, they are not removed).
     */
    public function update(UpdateTenantRequest $request, Tenant $tenant, ChangeSubscriptionPlan $changePlan): AdminTenantResource
    {
        $data = $request->validated();
        if (is_array($data['features'] ?? null)) {
            // A module set to null goes back to what the plan says.
            $data['features'] = array_filter($data['features'], fn (mixed $value): bool => $value !== null) ?: null;
        }
        $tenant->fill($data)->save();
        if ($tenant->wasChanged('plan')) {
            $changePlan->handle($tenant);
        }

        activity('platform')
            ->performedOn($tenant)
            ->event('tenant_updated')
            ->withProperties(['slug' => $tenant->slug, 'changes' => Arr::except($tenant->getChanges(), ['updated_at'])])
            ->log('Empresa actualizada');

        return new AdminTenantResource($tenant->loadCount('users')->load('subscription'));
    }

    /** Delete all tenant records after the operator confirms its slug. */
    public function destroy(Request $request, Tenant $tenant, TenantContext $context): Response
    {
        $request->validate(['confirm_slug' => ['required', 'string', Rule::in([$tenant->slug])]]);

        $filesRemoved = $context->run($tenant, fn (): bool => Storage::disk('tenant')->deleteDirectory(''));
        abort_unless($filesRemoved, 500, 'No se pudieron eliminar los archivos del tenant.');

        DB::transaction(function () use ($tenant, $context): void {
            $context->run($tenant, fn () => $tenant->delete());
            activity('platform')
                ->performedOn($tenant)
                ->event('tenant_deleted')
                ->withProperties(['slug' => $tenant->slug])
                ->log('Empresa eliminada con todos sus datos');
        });

        return response()->noContent();
    }
}
