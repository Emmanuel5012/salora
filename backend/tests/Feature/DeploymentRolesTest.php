<?php

namespace Tests\Feature;

use App\Support\Deployment\Roles;
use Tests\TestCase;

/** A deployment runs the hospital role, the central (marketplace) role, or both. Routes are registered at boot, so each case boots a fresh application. */
class DeploymentRolesTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('SALORA_ROLES');
        unset($_ENV['SALORA_ROLES'], $_SERVER['SALORA_ROLES']);
        parent::tearDown();
    }

    private function bootWithRoles(?string $roles): void
    {
        if ($roles === null) {
            putenv('SALORA_ROLES');
            unset($_ENV['SALORA_ROLES'], $_SERVER['SALORA_ROLES']);
        } else {
            putenv("SALORA_ROLES=$roles");
            $_ENV['SALORA_ROLES'] = $_SERVER['SALORA_ROLES'] = $roles;
        }
        $this->refreshApplication();
    }

    private function hasRoute(string $uri): bool
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->uri() === $uri) {
                return true;
            }
        }

        return false;
    }

    public function test_r1_by_default_both_roles_run(): void
    {
        $this->bootWithRoles(null);
        $this->assertTrue(Roles::hms());
        $this->assertTrue(Roles::central());
        $this->assertTrue($this->hasRoute('api/v1/public/meta'));
        $this->assertTrue($this->hasRoute('api/internal/domains/allowed'));
    }

    public function test_r2_a_hospital_only_deployment_has_no_marketplace_or_edge_routes(): void
    {
        $this->bootWithRoles('hms');
        $this->assertTrue(Roles::hms());
        $this->assertFalse(Roles::central());
        $this->assertFalse($this->hasRoute('api/v1/public/meta'));
        $this->assertFalse($this->hasRoute('api/internal/domains/allowed'));
        $this->assertFalse($this->hasRoute('integration/v1/oauth/token'), 'The integration hub is a central-role service.');
        $this->assertTrue($this->hasRoute('api/v1/domains'), 'The hospital still manages its own domains.');
    }

    public function test_r3_a_central_only_deployment_has_the_marketplace_routes(): void
    {
        $this->bootWithRoles('central');
        $this->assertFalse(Roles::hms());
        $this->assertTrue(Roles::central());
        $this->assertTrue($this->hasRoute('api/v1/public/meta'));
        $this->assertTrue($this->hasRoute('integration/v1/oauth/token'));
    }

    public function test_r4_an_unknown_role_is_ignored(): void
    {
        $this->bootWithRoles('hms,banana');
        $this->assertSame(['hms'], Roles::list());
        $this->bootWithRoles('centrl');
        $this->assertSame([], Roles::list(), 'A misspelt role grants nothing.');
        $this->assertFalse($this->hasRoute('api/v1/public/meta'));
    }
}
