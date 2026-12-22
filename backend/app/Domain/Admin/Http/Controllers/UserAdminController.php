<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Admin\Http\Requests\UpdateUserRequest;
use App\Domain\Admin\Http\Resources\AdminUserResource;
use App\Domain\Identity\Actions\ChangeUserPassword;
use App\Domain\Identity\Actions\UpdateTenantMember;
use App\Domain\Identity\Actions\UpdateUserAccount;
use App\Domain\Identity\Models\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin: every user of the platform, with the tenants each one belongs to.
 *
 * @tags Superadmin
 */
class UserAdminController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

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

        $this->loadRoles($users->items());

        return AdminUserResource::collection($users);
    }

    /**
     * Edit a user.
     *
     * Name, email, password and whether the account can sign in, plus the role
     * and access in each company the person already belongs to (`tenants`).
     */
    public function update(UpdateUserRequest $request, User $user, #[CurrentUser] User $admin, UpdateUserAccount $account, UpdateTenantMember $member, ChangeUserPassword $changePassword): AdminUserResource
    {
        /** @var array{name?: string, email?: string, password?: string, active?: bool, tenants?: list<array{id: int, role?: string, active?: bool}>} $data */
        $data = $request->validated();
        $active = array_key_exists('active', $data) ? $request->boolean('active') : null;

        if ($active === false && $user->is($admin)) {
            throw ValidationException::withMessages(['active' => __('tenancy.cannot_deactivate_self')]);
        }

        if (isset($data['password']) && $user->is($admin)) {
            throw ValidationException::withMessages(['password' => __('auth.own_password_elsewhere')]);
        }

        DB::transaction(function () use ($data, $active, $user, $account, $member, $changePassword) {
            $account->handle($user, array_intersect_key($data, ['name' => true, 'email' => true]));

            if (isset($data['password'])) {
                $changePassword->handle($user, $data['password']);
            }

            if ($active !== null && $active !== $user->isActive()) {
                $this->setActive($user, $active);
            }

            foreach ($data['tenants'] ?? [] as $index => $change) {
                $this->updateMembership($user, $index, $change, $member);
            }
        });

        $user->load(['tenants' => fn ($query) => $query->orderBy('name')]);
        $this->loadRoles([$user]);

        return new AdminUserResource($user);
    }

    private function setActive(User $user, bool $active): void
    {
        $user->forceFill(['deactivated_at' => $active ? null : now()])->save();

        if (! $active) {
            // Closes every open session.
            $user->tokens()->delete();
        }

        activity('users')
            ->performedOn($user)
            ->event($active ? 'user_activated' : 'user_deactivated')
            ->withProperties(['email' => $user->email])
            ->log($active ? 'Cuenta de usuario reactivada' : 'Cuenta de usuario desactivada');
    }

    /**
     * @param  array{id: int, role?: string, active?: bool}  $change
     */
    private function updateMembership(User $user, int $index, array $change, UpdateTenantMember $member): void
    {
        /** @var Tenant|null $tenant */
        $tenant = $user->tenants()->find($change['id']);

        if ($tenant === null) {
            throw ValidationException::withMessages(["tenants.{$index}.id" => __('tenancy.user_not_in_company')]);
        }

        $this->context->run($tenant, function () use ($user, $index, $change, $member) {
            $role = $change['role'] ?? null;

            if ($role !== null && ! Role::query()->where('name', $role)->exists()) {
                throw ValidationException::withMessages(["tenants.{$index}.role" => __('tenancy.role_unknown')]);
            }

            try {
                $member->handle($user, $role, isset($change['active']) ? (bool) $change['active'] : null);
            } catch (ValidationException $e) {
                // Point the message to the company it belongs to.
                throw ValidationException::withMessages(collect($e->errors())
                    ->mapWithKeys(fn (array $messages, string $field) => ["tenants.{$index}.{$field}" => $messages])
                    ->all());
            }
        });
    }

    /**
     * Sets each membership's role (`member_role`). Roles are isolated per
     * company, so they are read inside each company's context.
     *
     * @param  array<int, User>  $users
     */
    private function loadRoles(array $users): void
    {
        $memberships = collect($users)->flatMap(fn (User $user) => $user->tenants->map(fn (Tenant $tenant) => ['user' => $user->id, 'tenant' => $tenant]));

        foreach ($memberships->groupBy(fn (array $membership) => $membership['tenant']->id) as $group) {
            $tenant = $group->firstOrFail()['tenant'];
            $roles = $this->context->run($tenant, fn () => DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.tenant_id', $tenant->id)
                ->where('model_has_roles.model_type', (new User)->getMorphClass())
                ->whereIn('model_has_roles.model_id', $group->pluck('user'))
                ->pluck('roles.name', 'model_has_roles.model_id'));

            foreach ($group as $membership) {
                $membership['tenant']->setAttribute('member_role', $roles[$membership['user']] ?? null);
            }
        }
    }
}
