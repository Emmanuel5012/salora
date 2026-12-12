<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Keeps the permission catalogue and each organization's template roles in sync with config/salora.php. */
class RoleTemplateSync
{
    public function syncPermissions(): void
    {
        foreach (config('salora.permissions') as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function syncForOrganization(string $organizationId): void
    {
        $this->syncPermissions();
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($organizationId);

        try {
            $catalogue = config('salora.permissions');
            foreach (config('salora.role_templates') as $roleName => $permissions) {
                $role = Role::findOrCreate($roleName, 'web');
                $role->syncPermissions($permissions === ['*'] ? $catalogue : array_values(array_intersect($permissions, $catalogue)));
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }
    }

    public function assign(User $user, string $organizationId, string $roleName): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($organizationId);

        try {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->assignRole($roleName);
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    public function sync(User $user, string $organizationId, array $roleNames): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($organizationId);

        try {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->syncRoles($roleNames);
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }
}
