<?php

namespace App\Support\Deployment;

/**
 * What this deployment does. One codebase serves every deployment model; a deployment's roles decide which route groups exist:
 *   hms     the hospital system (tenant routes, the integration client)
 *   central the public marketplace, the integration hub, domain registry and platform administration
 * A shared-cloud deployment normally runs both; a hospital's own deployment runs hms only.
 */
class Roles
{
    public static function list(): array
    {
        // Only known roles count. A typo yields fewer roles, never extra ones: a deployment fails closed.
        return array_values(array_intersect(['hms', 'central'], array_map('strtolower', (array) config('salora.deployment.roles', ['hms', 'central']))));
    }

    public static function has(string $role): bool
    {
        return in_array($role, self::list(), true);
    }

    public static function hms(): bool
    {
        return self::has('hms');
    }

    public static function central(): bool
    {
        return self::has('central');
    }

    public static function model(): string
    {
        return (string) config('salora.deployment.model', 'shared_saas');
    }
}
