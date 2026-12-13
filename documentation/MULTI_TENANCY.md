# Multi-Tenancy (as implemented in Phase 1)

## Model

Shared database, shared tables. Every tenant-owned table has `organization_id CHAR(26)`. Tenants are `organizations`; people are global `users` who join organizations through `organization_memberships`.

## How the tenant is resolved

`ResolveTenant` middleware (`tenant` alias), after authentication:

1. Load the user's **active** memberships.
2. If `X-Organization` is sent, it must match one of those memberships, otherwise `403`. If absent: exactly one membership is used; several memberships need a default or the header (`422`).
3. The organization must be `pending` or `verified`. Suspended or closed organizations get `403`.
4. The tenant id and membership are stored in the request-scoped `TenantContext`, and the Spatie team id is set to the same organization.

The client can never pick an organization it does not belong to, and request bodies are never used to determine the tenant.

**The domain a request arrives on is not part of this.** With customer domains (`tenant_domains`), the Host header only selects *presentation* (name, colour, logo via `GET /api/v1/host/config`) and, when `SALORA_ENFORCE_HOSTS` is on, whether the request is served at all (an unknown, unverified, suspended or removed host is a 404 before any application code). What a person may see is still decided by who they are signed in as, so a user of organization A who arrives on organization B's domain gets only organization A's data (test `x2`).
## How isolation is enforced

| Layer | Mechanism |
|---|---|
| Reads | `BelongsToTenant` adds `TenantScope`: `WHERE organization_id = <context>`. **No context = `WHERE 1 = 0`** (fails closed). |
| Writes | `organization_id` is not mass-assignable; it is set from the context on `creating`. Creating with a different organization throws `TenantViolation`. Changing it later throws. |
| Lookups by id | Controllers use the scoped query, so another tenant's id is a `404`, not a `403` (no existence leak). |
| Validation | `exists` rules for tenant references include `where organization_id = <context>`. |
| Database | Composite foreign keys (`departments (organization_id, facility_id) -> facilities (organization_id, id)`). Even code that bypasses the model layer cannot attach a department to another tenant's facility. |
| Roles | Spatie teams: roles are rows per organization; the same user can hold different roles in different organizations. |
| Cross-tenant code | `TenantContext::withoutTenancy()` and `runAs($orgId, ...)` are explicit; use sparingly (provisioning, platform jobs). |

Queue jobs and artisan commands have no request, so they must call `runAs($organizationId, ...)` explicitly. Long-running workers (Octane) must call `TenantContext::clear()` between requests; the middleware already does this in `finally`.

## Facility scope inside a tenant

`OrganizationMembership::accessibleFacilityIds()`:
- holders of `facilities.access_all` (Owner, Hospital Administrator, Medical Director): all facilities of the organization;
- everyone else: only facilities in `user_facilities`; none assigned means none visible.

## Dedicated databases (enterprise)

`organizations.dedicated_connection` reserves the hook. The connection resolver is a Phase 11 task.

## Tests

`tests/Feature/TenantIsolationTest.php` covers: listing, read/update by foreign id, client-supplied organization id, foreign `X-Organization`, fail-closed scope, cross-tenant department (app layer and DB layer), user/role/audit listing isolation, and suspended organizations.
