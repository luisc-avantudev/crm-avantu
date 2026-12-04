<?php

namespace App\Domain\Identity;

use Spatie\Permission\Models\Permission;

/**
 * Catalog of permissions (module.action) and of the roles every new tenant
 * starts with. Permissions are global; roles belong to each tenant.
 */
final class Permissions
{
    public const GUARD = 'web';

    public const USERS_VIEW = 'users.view';

    public const USERS_MANAGE = 'users.manage';

    public const ROLES_VIEW = 'roles.view';

    public const SETTINGS_MANAGE = 'settings.manage';

    public const AUDIT_VIEW = 'audit.view';

    public const ACCOUNTS_VIEW = 'accounts.view';

    public const ACCOUNTS_MANAGE = 'accounts.manage';

    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MEMBER = 'member';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::USERS_VIEW,
            self::USERS_MANAGE,
            self::ROLES_VIEW,
            self::SETTINGS_MANAGE,
            self::AUDIT_VIEW,
            self::ACCOUNTS_VIEW,
            self::ACCOUNTS_MANAGE,
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function defaultRoles(): array
    {
        return [
            self::ROLE_OWNER => self::all(),
            self::ROLE_ADMIN => [self::USERS_VIEW, self::USERS_MANAGE, self::ROLES_VIEW, self::AUDIT_VIEW, self::ACCOUNTS_VIEW, self::ACCOUNTS_MANAGE],
            self::ROLE_MEMBER => [self::USERS_VIEW, self::ACCOUNTS_VIEW],
        ];
    }

    /**
     * Create the permissions that do not exist yet (idempotent).
     */
    public static function sync(): void
    {
        foreach (self::all() as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }
    }
}
