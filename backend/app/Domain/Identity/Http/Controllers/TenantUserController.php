<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\Actions\AddUserToTenant;
use App\Domain\Identity\Actions\RemoveUserFromTenant;
use App\Domain\Identity\Http\Requests\StoreTenantUserRequest;
use App\Domain\Identity\Http\Requests\UpdateTenantUserRequest;
use App\Domain\Identity\Http\Resources\UserResource;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Users of the current tenant.
 *
 * @tags Usuarios
 */
class TenantUserController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * List the tenant's users.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::USERS_VIEW);

        $users = $this->tenant()->users()
            ->with('roles')
            ->when($request->string('search')->trim()->toString(), fn ($query, string $search) => $query->where(
                fn ($query) => $query->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")
            ))
            ->orderBy('name')
            ->paginate(min(100, max(1, $request->integer('per_page', 25))));

        return UserResource::collection($users);
    }

    /**
     * Add a person to the tenant (creates the account if it does not exist).
     */
    public function store(StoreTenantUserRequest $request, AddUserToTenant $addUser): JsonResponse
    {
        $tenant = $this->tenant();

        $user = DB::transaction(function () use ($request, $tenant, $addUser) {
            $email = Str::lower($request->string('email')->toString());
            $user = User::query()->where('email', $email)->first();

            if ($user === null) {
                if (! $request->filled('name') || ! $request->filled('password')) {
                    throw ValidationException::withMessages(['name' => __('tenancy.new_user_requires_name_and_password')]);
                }

                $user = User::query()->create([
                    'email' => $email,
                    'name' => $request->string('name')->toString(),
                    'password' => $request->string('password')->toString(),
                ]);
            }

            $addUser->handle($tenant, $user, $request->string('role')->toString());

            return $user;
        });

        return (new UserResource($user->load('roles')))->response()->setStatusCode(201);
    }

    /**
     * Change a user's role in this tenant.
     */
    public function update(UpdateTenantUserRequest $request, int $user): UserResource
    {
        $member = $this->member($user);
        $role = $request->string('role')->toString();

        if ($member->hasRole(Permissions::ROLE_OWNER) && $role !== Permissions::ROLE_OWNER
            && User::role(Permissions::ROLE_OWNER)->whereHas('tenants', fn ($q) => $q->whereKey($this->tenant()->id))->count() <= 1) {
            throw ValidationException::withMessages(['role' => __('tenancy.last_owner')]);
        }

        $member->syncRoles([$role]);

        activity('users')
            ->performedOn($member)
            ->event('role_changed')
            ->withProperties(['email' => $member->email, 'role' => $role])
            ->log('Rol de usuario actualizado');

        return new UserResource($member->load('roles'));
    }

    /**
     * Remove a user from this tenant.
     */
    public function destroy(int $user, RemoveUserFromTenant $remove): Response
    {
        Gate::authorize(Permissions::USERS_MANAGE);

        $remove->handle($this->member($user));

        return response()->noContent();
    }

    private function tenant(): Tenant
    {
        return $this->context->getOrFail();
    }

    /**
     * A user of the current tenant; other users are a 404, even if they exist.
     */
    private function member(int $id): User
    {
        /** @var User */
        return $this->tenant()->users()->findOrFail($id);
    }
}
