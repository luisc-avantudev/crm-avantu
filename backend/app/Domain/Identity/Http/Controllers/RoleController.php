<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * @tags Usuarios
 */
class RoleController extends Controller
{
    /**
     * The tenant's roles and their permissions.
     *
     * @response array{data: list<array{name: string, permissions: list<string>}>}
     */
    public function index(): JsonResponse
    {
        Gate::authorize(Permissions::ROLES_VIEW);

        $roles = Role::query()->with('permissions')->orderBy('id')->get()
            ->map(fn (Role $role) => [
                'name' => $role->name,
                'permissions' => $role->permissions->pluck('name')->values()->all(),
            ]);

        return response()->json(['data' => $roles->values()->all()]);
    }
}
