<?php

namespace App\Domain\Tenancy\Http\Controllers;

use App\Domain\Tenancy\Http\Requests\UpdateTenantSettingsRequest;
use App\Domain\Tenancy\Http\Resources\CurrentTenantResource;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;

/**
 * @tags Empresa
 */
class CurrentTenantController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * The current tenant (from the X-Tenant header), its modules and the user's permissions.
     */
    public function show(): CurrentTenantResource
    {
        return new CurrentTenantResource($this->context->getOrFail());
    }

    /**
     * Update the tenant's name and regional settings.
     */
    public function update(UpdateTenantSettingsRequest $request): CurrentTenantResource
    {
        $tenant = $this->context->getOrFail();
        $tenant->fill($request->validated())->save();

        activity('settings')
            ->performedOn($tenant)
            ->event('updated')
            ->withProperties(['changes' => $tenant->getChanges()])
            ->log('Configuración de la empresa actualizada');

        return new CurrentTenantResource($tenant);
    }
}
