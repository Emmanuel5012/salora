<?php

namespace App\Support\Tenancy;

use App\Modules\Identity\Models\OrganizationMembership;
use RuntimeException;

/**
 * Holds the tenant for the current request / job. It is set ONLY from authenticated
 * context (ResolveTenant middleware) or explicitly by trusted server code. Never from
 * an untrusted client-supplied organization id.
 *
 * Fail-closed: with no tenant set, tenant-scoped queries return nothing.
 */
final class TenantContext
{
    private ?string $organizationId = null;

    private ?OrganizationMembership $membership = null;

    private bool $bypass = false;

    public function set(?string $organizationId, ?OrganizationMembership $membership = null): void
    {
        $this->organizationId = $organizationId;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->set(null, null);
        $this->bypass = false;
    }

    public function id(): ?string
    {
        return $this->organizationId;
    }

    public function requireId(): string
    {
        return $this->organizationId ?? throw new RuntimeException('No tenant context is set.');
    }

    public function membership(): ?OrganizationMembership
    {
        return $this->membership;
    }

    public function bypassing(): bool
    {
        return $this->bypass;
    }

    /** Run trusted platform code across tenants. Use sparingly. */
    public function withoutTenancy(callable $callback): mixed
    {
        $previous = $this->bypass;
        $this->bypass = true;
        try {
            return $callback();
        } finally {
            $this->bypass = $previous;
        }
    }

    /** Run code as a specific tenant (jobs, provisioning), restoring the previous state after. */
    public function runAs(string $organizationId, callable $callback): mixed
    {
        $previousId = $this->organizationId;
        $previousMembership = $this->membership;
        $previousBypass = $this->bypass;
        $this->set($organizationId, null);
        $this->bypass = false;
        try {
            return $callback();
        } finally {
            $this->set($previousId, $previousMembership);
            $this->bypass = $previousBypass;
        }
    }
}
