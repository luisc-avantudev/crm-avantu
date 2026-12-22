<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\Actions\AddUserToTenant;
use App\Domain\Identity\Actions\ChangeUserPassword;
use App\Domain\Identity\Actions\RemoveUserFromTenant;
use App\Domain\Identity\Actions\UpdateTenantMember;
use App\Domain\Identity\Actions\UpdateUserAccount;
use App\Domain\Identity\Http\Requests\StoreTenantUserRequest;
use App\Domain\Identity\Http\Requests\UpdateTenantUserRequest;
use App\Domain\Identity\Http\Resources\UserResource;
use App\Domain\Identity\Permissions;
use App\Domain\Identity\TenantOwners;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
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
    public function __construct(private readonly TenantContext $context, private readonly TenantOwners $owners) {}

    /**
     * List the tenant's users.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::USERS_VIEW);

        $users = $this->tenant()->users()
            ->with('roles')
            ->withCount('tenants')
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
    public function store(StoreTenantUserRequest $request, AddUserToTenant $addUser, #[CurrentUser] User $actor): JsonResponse
    {
        $tenant = $this->tenant();
        $this->owners->authorize($actor, role: $request->string('role')->toString());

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

        return (new UserResource($this->member($user->id)))->response()->setStatusCode(201);
    }

    /**
     * Edit a user of this tenant: name, email, password, role and access.
     *
     * Name, email and password belong to the account, so they are locked when the
     * person also uses it in another company (`shared_account`). A new password
     * closes the person's sessions; to change your own use `/me/password`.
     */
    public function update(UpdateTenantUserRequest $request, int $user, UpdateUserAccount $account, UpdateTenantMember $updateMember, ChangeUserPassword $changePassword, #[CurrentUser] User $actor): UserResource
    {
        $member = $this->member($user);
        $role = $request->filled('role') ? $request->string('role')->toString() : null;
        $active = $request->has('active') ? $request->boolean('active') : null;
        /** @var array{name?: string, email?: string} $data */
        $data = $request->safe()->only(['name', 'email']);

        $this->owners->authorize($actor, $member, $role);

        if ($active === false && $member->is($actor)) {
            throw ValidationException::withMessages(['active' => __('tenancy.cannot_deactivate_self')]);
        }

        if ($active === true && ! $member->isActive()) {
            throw ValidationException::withMessages(['active' => __('tenancy.account_deactivated')]);
        }

        $password = $request->filled('password') ? $request->string('password')->toString() : null;
        if ($password !== null && $member->is($actor)) {
            throw ValidationException::withMessages(['password' => __('auth.own_password_elsewhere')]);
        }
        if ($password !== null && ! $actor->is_superadmin && $member->isSharedAccount()) {
            throw ValidationException::withMessages(['password' => __('tenancy.shared_account_locked')]);
        }

        $changesAccount = ($data['name'] ?? $member->name) !== $member->name || ($data['email'] ?? $member->email) !== $member->email;
        if ($changesAccount && ! $member->is($actor) && ! $actor->is_superadmin && $member->isSharedAccount()) {
            throw ValidationException::withMessages(['email' => __('tenancy.shared_account_locked')]);
        }

        DB::transaction(function () use ($account, $updateMember, $changePassword, $member, $data, $password, $role, $active) {
            $account->handle($member, $data);
            $updateMember->handle($member, $role, $active);
            if ($password !== null) {
                $changePassword->handle($member, $password);
            }
        });

        return new UserResource($this->member($user));
    }

    /**
     * Remove a user from this tenant.
     */
    public function destroy(int $user, RemoveUserFromTenant $remove, #[CurrentUser] User $actor): Response
    {
        Gate::authorize(Permissions::USERS_MANAGE);

        $member = $this->member($user);
        $this->owners->authorize($actor, $member);
        $remove->handle($member);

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
        return $this->tenant()->users()->with('roles')->findOrFail($id);
    }
}
