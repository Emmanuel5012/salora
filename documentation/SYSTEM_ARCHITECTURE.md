# System Architecture

Status: Phase 0 draft. Version 0.1. Last updated 2026-12-12.

## 1. Product overview

Salora is one platform with three products that share identity, APIs and data-sharing rules:

| Product | Audience | Surface |
|---|---|---|
| A. Hospital Management System (HMS) | Hospitals, clinics, networks | Flutter portals, mobile apps |
| B. Healthcare Discovery Marketplace | Patients (public) | Next.js (SSR, SEO), Flutter patient app |
| C. Provider Network | Independent pharmacies, labs, diagnostic centres, ambulance, home care | Flutter provider portal, integration APIs |

## 2. Architectural style

**Modular monolith** (Laravel), one deployable, strict module boundaries. No microservices until a measured need exists.

```
                 +-------------------+     +--------------------+
  Flutter apps ->|                   |     |  MySQL 8 (primary) |
  Next.js web  ->|  Laravel API      |<--->|  Redis (cache,     |
  3rd parties  ->|  /api/v1          |     |  queues, holds)    |
                 |  modules/*        |<--->|  S3 object storage |
  Edge node  <-->|  sync engine      |     +--------------------+
                 +---------+---------+
                           |  adapters (ports/interfaces)
        SMS | Email | Payments | Video | Maps | Insurers | PACS | Analyzers | Ambulance dispatch
```

### 2.1 Module layout (backend)

Each module lives in `backend/app/Modules/<Name>` with its own Models, Policies, Http (Controllers, Requests, Resources), Services, Events, Jobs, database migrations and routes. Modules talk to each other through **service interfaces and domain events**, not by reaching into each other's models.

Planned modules:

`Platform` (organizations, subscriptions, modules, platform audit) ·
`Identity` (users, roles, permissions, MFA, sessions, access grants, break-glass) ·
`Facilities` · `Patients` · `Scheduling` (appointments, queues) · `Clinical` (EMR) · `Nursing` ·
`Laboratory` · `Radiology` · `Pharmacy` · `Inventory` · `Finance` · `Insurance` ·
`Admissions` · `Emergency` · `Theatre` · `HumanResources` · `Communication` · `Reporting` ·
`Marketplace` (providers, discovery, reviews, packages, ambulance, home care, telemedicine) ·
`Booking` (unified booking engine) · `Sync` (offline sync) · `Integrations` (adapters, API clients) · `Audit`.

### 2.2 Layers inside a module

`Controller (thin)` -> `FormRequest (validation)` -> `Policy (authorization)` -> `Service / Action (business logic, transactions)` -> `Model / Repository` -> DB. No business logic in controllers or Flutter widgets.

## 3. Multi-tenancy

Shared database, shared tables, `organization_id` on every tenant-owned row, `facility_id` where applicable. Enforcement is on the backend:

1. Tenant context is resolved from the **authenticated principal** (token -> user -> active membership), never from a client-supplied organization id. A client may *select* among memberships it actually holds, via a validated header (`X-Organization`), and the server verifies membership.
2. A `BelongsToTenant` trait applies a global scope and auto-fills `organization_id` on create.
3. Queries that bypass the scope (platform jobs) must call `withoutTenancy()` explicitly, which is logged.
4. Database-level defence: composite foreign keys / unique indexes include `organization_id` where cross-tenant references would be dangerous.
5. Automated isolation tests exercise every tenant-owned endpoint with a second tenant's token.

Enterprise customers can run a **dedicated database**: the tenant resolver maps organization -> connection. The default is shared; the abstraction is designed in from the start (see MULTI_TENANCY.md).

## 4. Identity and access

- Sanctum personal access tokens (short-lived access + refresh rotation) for first-party apps; OAuth 2.0 (Passport or a dedicated authorization server) only for third-party integrations, introduced when needed.
- Spatie Laravel Permission with **teams** enabled, team key = `organization_id`, so a user can hold different roles in different organizations.
- Facility/department/resource scoping is layered on top: `user_facilities`, `user_departments`, and policy checks for care relationships (e.g. a doctor reaches a patient through an encounter, assignment or active access grant).
- Platform roles are a separate guard/scope and **do not** imply clinical-data access. Support access to tenant data goes through `access_grants` (justified, time-limited, approved, audited).
- Break-glass: emergency access with mandatory justification, time box, immediate alert, retrospective review queue.
- MFA (TOTP first), lockout, suspicious-login detection, session listing/revocation.

## 5. Booking engine

Single `Booking` module, polymorphic by service category. Instant mode: slot hold (Redis TTL + `appointment_holds` row) -> confirm/pay -> confirmed. Request mode: request -> provider accept/decline/counter -> patient confirm. Double-booking is prevented at the database (unique constraint on slot occupancy + `SELECT ... FOR UPDATE` in a transaction), not by client checks. Idempotency keys on mutating endpoints. Full status history table.

## 6. Marketplace and data boundaries

Public endpoints read from **marketplace projection tables** (`healthcare_providers`, `provider_locations`, listing tables), never from clinical tables. This makes accidental PHI exposure structurally hard. Hospitals on the HMS publish selected data to their listing; independent providers manage the same listing via the provider portal. Verification status is set only by platform verification workflows, never by payment or subscription tier. Sponsored placements are a separate flagged attribute and are always labelled in responses.

Geo search: MySQL `POINT SRID 4326` with `SPATIAL INDEX`, `ST_Distance_Sphere` for distance and bounding-box prefilter for index use. A `MapProvider` interface keeps the map vendor swappable.

## 7. Hybrid / offline architecture

Cloud is the system of record for cloud-hosted tenants. On-premises tenants run an **edge node** (same Laravel code, local MySQL/Redis) that synchronizes with the cloud.

- Devices register (`sync_devices`); every mutating action emits an immutable `sync_event` with a client-generated ULID, device id, sequence number, and payload hash.
- Push is idempotent (event id unique). Pull uses per-device checkpoints.
- **No last-write-wins for clinical, financial or inventory data.** Strategy by data class:
  - Clinical notes: append-only versions/amendments; concurrent edits become new versions, flagged for review.
  - Financial: append-only ledger entries; balances derived.
  - Inventory: stock movements ledger; balances derived.
  - Demographics: field-level merge with conflict queue for human resolution.
- Conflicts persist in `sync_conflicts` until resolved and audited.
- Local cache scope, retention and encryption are specified in OFFLINE_SYNCHRONIZATION.md (Phase 10). The schema and event model are fixed in Phase 1 so IDs (ULID) and append-only patterns are used from day one.

## 8. Frontend

- **Flutter** monorepo (melos): apps `platform_admin`, `hospital_portal`, `staff_app`, `patient_app`; packages `core`, `api_client`, `authentication`, `design_system`, `shared_models`, plus feature packages. State management: Riverpod. API client generated from OpenAPI.
- **Next.js** `marketplace-web`: server-rendered public discovery, structured data (schema.org), sitemap, consumes only `/api/v1/marketplace/*`.

## 9. Infrastructure

Docker Compose for local and single-host deployments (php-fpm, nginx, queue worker, scheduler, Reverb, MySQL, Redis, MinIO as S3-compatible store, Mailpit). AWS target: ECS/Fargate or EC2, RDS MySQL, ElastiCache Redis, S3, CloudWatch; Terraform later. GitHub Actions for CI/CD. Secrets via environment / AWS Secrets Manager; none in the repo.

## 10. Cross-cutting concerns

| Concern | Approach |
|---|---|
| Audit | `audit_logs` + `audit_log_changes`, written by an observer/trait for tenant models and explicitly for reads of sensitive records; hash-chained so tampering is detectable |
| Encryption | Laravel encrypted casts for sensitive identifiers; searchable fields use blind index (HMAC); TLS in transit; encrypted backups |
| Money | Integer minor units + ISO currency code; never floats |
| Time | Stored UTC; facility timezone applied at the edge |
| IDs | ULID on tenant-owned and offline-capable records; bigint internal where never exposed |
| API | `/api/v1`, uniform envelope, RFC 7807-style errors, rate limits per route group, OpenAPI via scribe/l5-swagger |
| Integrations | Port/adapter per vendor; every adapter has a null/fake implementation and `integration_logs` |
| Jobs | Redis queues, retries with backoff, failed-job visibility |

## 11. Key decisions and assumptions

See [DECISIONS.md](DECISIONS.md).
