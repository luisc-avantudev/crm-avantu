<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Admin\Http\Resources\AdminUserResource;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Superadmin: every user of the platform, with the tenants each one belongs to.
 * Read-only; each tenant manages its own users and roles.
 *
 * @tags Superadmin
 */
class UserAdminController extends Controller
{
    /**
     * List users.
     *
     * Filters: `search` (name or email), `tenant` (tenant id), `superadmin` (1 to list only superadmins).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $search = $request->string('search')->trim()->toString();
        $tenant = $request->integer('tenant');

        $users = User::query()
            ->with(['tenants' => fn ($query) => $query->orderBy('name')])
            ->when($search !== '', fn ($query) => $query->where(
                fn ($query) => $query->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")
            ))
            ->when($tenant > 0, fn ($query) => $query->whereHas('tenants', fn ($query) => $query->whereKey($tenant)))
            ->when($request->boolean('superadmin'), fn ($query) => $query->where('is_superadmin', true))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return AdminUserResource::collection($users);
    }
}
