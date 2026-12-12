<?php

namespace App\Http\Middleware;

use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Platform\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Establishes the tenant from AUTHENTICATED context. The optional X-Organization header only
 * selects among organizations the user is actually an active member of; it is never trusted on its own.
 */
class ResolveTenant
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->clear();
        $user = $request->user();

        if (! $user) {
            return $this->deny('unauthenticated', 'Authentication required.', 401);
        }

        // Platform staff are not tenant members; they never reach tenant data through this path.
        $memberships = OrganizationMembership::forUser($user->id)->where('status', 'active')->get();

        $requested = $request->header('X-Organization');
        if ($requested) {
            $membership = $memberships->firstWhere('organization_id', $requested);
            if (! $membership) {
                return $this->deny('forbidden', 'You are not a member of the requested organization.', 403);
            }
        } elseif ($memberships->count() === 1) {
            $membership = $memberships->first();
        } elseif ($memberships->count() > 1) {
            $membership = $memberships->firstWhere('is_default', true);
            if (! $membership) {
                return $this->deny('organization_required', 'Select an organization using the X-Organization header.', 422);
            }
        } else {
            return $this->deny('forbidden', 'You do not belong to any organization.', 403);
        }

        $organization = Organization::query()->find($membership->organization_id);
        if (! $organization || ! $organization->isOperational()) {
            return $this->deny('organization_unavailable', 'This organization is not currently active.', 403);
        }

        $this->tenant->set($organization->id, $membership);
        app(PermissionRegistrar::class)->setPermissionsTeamId($organization->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $request->attributes->set('organization', $organization);

        try {
            return $next($request);
        } finally {
            $this->tenant->clear();
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        }
    }

    private function deny(string $code, string $message, int $status): Response
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
