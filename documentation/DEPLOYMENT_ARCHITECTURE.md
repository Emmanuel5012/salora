# Deployment Architecture: private domains, independent hosting and central marketplace integration

Status: **design only. Nothing in this document is implemented yet, and nothing here has been verified by running it.** It answers the requirement "private hospital domains, independent hosting and central marketplace integration". It must be reviewed, and the open decisions in section 14 answered, before implementation starts. The wire contract is in `INTEGRATION_API.md`, the sequence diagrams are in `INTEGRATION_SEQUENCES.md`, the database additions are in section 9 of this document and mirrored in `DATABASE_DESIGN.md`, and the test plan is in `TESTING_STRATEGY.md` (section "Deployment and integration").

Where this document says **built**, it refers to code that exists today; everything else is **proposed**.

## 1. What is being asked, in one paragraph

A hospital may run Salora in three ways (shared cloud, its own dedicated cloud deployment, or its own servers), may use its own domain names for its portals, and may keep its clinical records under its own control, while its public information, services and bookable availability still appear in the one central marketplace, and patients can ask to book from the marketplace regardless of where that hospital's system lives. All three ways run the **same software and the same contracts**: no forks.

## 2. Principles (these decide the hard cases)

1. **One codebase, one set of contracts.** Differences between deployment models are configuration and transport, never code paths that only one model exercises. Shared SaaS uses the same integration contract through an in-process transport; the conformance tests run against every transport.
2. **The hospital's system is authoritative for its own scheduling and clinical data.** The marketplace holds a published, possibly stale *copy* of what the hospital authorized for the public. A booking is only real when the hospital's own scheduler accepts it.
3. **Publish by authorization, never by default.** Public discovery shows only fields the provider has explicitly authorized, built from allow-lists (the rule the public marketplace already follows).
4. **Minimum necessary data crosses the boundary.** A booking request carries the requester's contact details, the requested service and the preferred time. Nothing clinical crosses by default; extra clinical exchange needs an explicit, recorded authorization and a separate secure workflow (section 11).
5. **Outbound first.** A hospital behind a firewall should never need to expose its server or database. The hospital connector dials out; the centre never dials in unless the hospital has chosen a reachable webhook endpoint.
6. **Authority comes from authenticated identity, never from a name in a request.** A Host header, a subdomain, a header or a body field is never used to decide what someone may access (section 5).
7. **Fail closed and say so.** An unverified domain does not route. A disconnected hospital shows as "not currently taking online requests", not as "available". An undeliverable booking becomes a visible failure, never silent loss.
8. **No claim without a test.** Each capability in section 13 is "working" only when its named test has been run and passed.

## 3. The three deployment models

All three run the same application image/build with different configuration (`SALORA_DEPLOYMENT_MODEL`, `SALORA_INSTANCE_ID`, section 4).

| | A. Shared SaaS | B. Dedicated cloud | C. Hospital-owned on-premises |
|---|---|---|---|
| Who runs it | Salora | Salora (or an agreed partner) | The hospital or its hosting administrator |
| Application and database | Shared application; shared database with `organization_id` isolation (**built**) | One application deployment and its own database per hospital | The hospital's servers and database |
| Tenants per instance | Many organizations | One organization (may have several facilities) | One organization |
| Custom domains | Yes: hostnames routed to the shared edge, certificates issued automatically | Yes: on the hospital's dedicated edge; certificates automatic or managed by the hospital | Yes: entirely the hospital's DNS and certificates |
| Central marketplace connection | In-process transport (same contract) | Outbound connector or webhook over HTTPS; VPN optional | Outbound connector (preferred); webhook only if the hospital chooses to be reachable; VPN optional |
| Who controls backups, patching | Salora | Salora, to the contract | The hospital |
| Updates | Continuous, by Salora | Scheduled with the customer | By the hospital, within a supported-version window (section 12) |

The central platform ("Salora Central") is itself the same code running with the central role enabled: it serves the public marketplace and the integration hub (`/integration/v1`), holds domain registry and published provider data, and runs platform administration. In Shared SaaS the central role and the hospital role run in one deployment.

**Roles, not forks.** A deployment has `SALORA_ROLES` containing `hms`, `central`, or both. The `central` role enables the integration hub routes, the public marketplace routes and the platform administration routes; the `hms` role enables the hospital routes and the integration client (the gateway, section 7). A hospital deployment normally runs `hms` only; the central deployment runs `central` and `hms` (for shared SaaS tenants). Routes of a role that is not enabled do not exist.

## 4. Components

```mermaid
flowchart LR
  subgraph Public
    V[Visitor browser or phone]
  end
  subgraph Central["Salora Central (central role)"]
    MW[Marketplace website<br/>Next.js]
    PA[Public API<br/>/api/v1/public]
    HUB[Integration hub<br/>/integration/v1]
    REG[Domain registry and<br/>certificate monitor]
    PUB[(Published provider data<br/>provider_public_profiles<br/>provider_service_publications)]
    EDGE[Shared edge<br/>TLS termination, host routing]
  end
  subgraph Shared["Shared SaaS HMS (hms role)"]
    HMS1[HMS application<br/>many organizations]
    GW1[Gateway: in-process transport]
  end
  subgraph Dedicated["Dedicated cloud HMS"]
    HMS2[HMS application<br/>one organization]
    GW2[Gateway: connector or webhook]
  end
  subgraph OnPrem["Hospital on-premises"]
    HMS3[HMS application and database]
    GW3[Outbound connector]
  end
  V --> MW --> PA --> PUB
  V --> EDGE --> HMS1
  HMS1 --- GW1 --- HUB
  GW2 -- HTTPS, OAuth client credentials --> HUB
  GW3 -- outbound HTTPS only --> HUB
  HUB --> PUB
  HUB -. signed webhook, if the hospital is reachable .-> GW2
  REG --> EDGE
```

Trust boundaries: the visitor is untrusted; the website is a client of the public API only; the hub trusts only authenticated connections, and only for the scopes and the one organization each connection is bound to; a hospital deployment trusts the hub only for events it can verify (signature, replay window, event id).

## 5. Custom domains and host routing

### 5.1 What a domain is for

A hospital registers hostnames such as `portal.hospital.com.ng`, `hms.hospital.com.ng`, `patients.hospital.com.ng`, `appointments.hospital.com.ng`. Each has a **purpose** (`staff_portal`, `patient_portal`, `appointments`, `public_profile`), belongs to one organization, optionally to one facility, and may be the organization's **primary** domain for that purpose (at most one primary per organization and purpose; any others are secondary).

The existing table `organization_domains` (unused today: `domain`, `verified_at`) becomes `tenant_domains` by migration (it is empty), so there is one domain table, not two.

### 5.2 Lifecycle (a domain is never active before both proofs)

```mermaid
stateDiagram-v2
  [*] --> pending_verification: registered by a hospital administrator
  pending_verification --> ownership_verified: TXT record found with the token
  ownership_verified --> routing_verified: CNAME or A record points at the edge
  routing_verified --> certificate_pending: eligible
  certificate_pending --> active: certificate served and checked
  active --> suspended: platform or administrator action, or certificate expired
  suspended --> active: reinstated and re-checked
  pending_verification --> failed: not verified within 7 days
  ownership_verified --> failed: routing not verified within 7 days
  failed --> pending_verification: retried with a new token
  active --> removed: administrator removes it
  suspended --> removed
```

- **Ownership proof (TXT).** The system issues a random token and shows the record to create: name `_salora-verification.<hostname>`, type `TXT`, value `salora-verify=<token>`. A scheduled job and a "check now" button resolve the record (through the system resolver, then a second public resolver to avoid one resolver's cache) and require the token to match. The token is stored encrypted (so the instructions can be shown again while the domain is pending) and erased as soon as ownership is verified. A token is bound to one hostname and one organization, expires after 7 days, and is single-use.
- **Routing proof (CNAME).** For a subdomain the hospital creates a `CNAME` to the edge hostname shown (for example `tenants.<platform-domain>`); for an apex domain, the `A`/`AAAA` addresses of the edge. The system resolves the hostname and requires it to land on the edge. Ownership and routing are separate proofs: owning the TXT does not make a domain route.
- **Conflict rule.** A hostname can be owned by only one organization at a time (a unique constraint on the normalized hostname), and a hostname that is `active` for one organization cannot be registered by another. Removing a domain releases it only after a cooling-off period, so a lapsed hostname cannot be claimed to receive another tenant's traffic.
- **Activation and suspension.** Only the system activates a domain, only after both proofs and a certificate check; a platform administrator or the hospital administrator can suspend it at any time. Every transition is audited.
- **Normalization.** Hostnames are lower-cased, IDN-converted, must be fully qualified, and may not be IP addresses, wildcards, the platform's own domains, or a reserved/blocked list.

### 5.3 Routing, and why the Host header is not authority

The edge terminates TLS and forwards the request with the original host. The application then:

1. Accepts the Host only if it matches an **active** `tenant_domains` row or a platform-configured host (`TrustHosts` with a cached list). Anything else is a 404 before any tenant code runs.
2. Resolves the row to a **candidate** organization (and facility). The candidate is used only for **presentation**: branding, the sign-in page's organization, default facility filters.
3. **Authorization is unchanged**: the request still needs an authenticated user and the existing rule applies (the membership must exist and be active; `X-Organization` only selects among memberships the user holds). Signing in on `portal.hospital-a.com.ng` as a user who is not a member of hospital A grants nothing. A client-supplied tenant identifier in a header, query or body is ignored for authorization (the current behaviour, now covered by a test for domains too).
4. The proxy that sets the host is trusted only from configured proxy addresses (`TRUSTED_PROXIES`, **built**); a request that reaches the application directly with a forged Host is rejected by step 1.

### 5.4 Certificates

A `CertificateProvider` contract with drivers; each domain records its `certificate_mode`:

| Mode | Used for | Who does what |
|---|---|---|
| `managed` | Shared SaaS custom domains | The edge obtains and renews certificates automatically. **Proposed provider: an ACME edge with on-demand TLS** (for example Caddy): before issuing for a hostname the edge asks the application (`GET /api/internal/domains/allowed?domain=`, authenticated with a shared secret header and reachable only from the edge) whether the hostname is an eligible domain (both proofs done, not suspended). Alternatives behind the same contract: a CDN's custom-hostname product. **No provider is integrated today.** |
| `manual` | Dedicated cloud (if the hospital prefers) and on-premises | The hospital or its hosting administrator installs and renews certificates. The system only **monitors**: it connects to the hostname over TLS on a schedule, records issuer, subject alternative names, expiry and chain validity, and raises warnings at 30, 14 and 7 days and on expiry. |

Certificate monitoring applies to every active domain in every mode: `certificate_status` (`unknown`, `valid`, `expiring`, `expired`, `mismatch`, `unreachable`), `certificate_expires_at`, `last_checked_at`. An expired or mismatched certificate suspends nothing automatically for staff portals (to avoid locking out a hospital) but raises an alert to the hospital administrator and the platform; it does set the status shown on the status screens.

**What can and cannot be tested here.** DNS and ACME require a public domain and the public internet. The unit and feature tests use a fake resolver and a fake provider; the certificate monitor is tested against a local TLS server with a generated certificate. Real DNS verification and real certificate issuance will be verified only in a staging environment with a domain we control, and are **not verified** until then.

## 6. Integration: who talks to whom

The hub is the only thing a hospital deployment talks to. Two delivery paths carry the same events, so a hospital's network position does not change the contract:

- **Pull (outbound connector).** The hospital's connector authenticates, long-polls `GET /integration/v1/events` for events addressed to it, processes them, and acknowledges. Nothing inbound is needed. This is the default for on-premises and for any hospital that does not want to open a port.
- **Push (signed webhook).** If the hospital deployment is reachable (dedicated cloud, or on-premises with a published endpoint), the hub delivers events to a registered HTTPS endpoint with a signed request and the hospital acknowledges in the response. Retries follow section 7.

A connection uses one path; it can be changed without changing anything else. **In-process transport** (shared SaaS) calls the same handlers inside one application, so a shared-SaaS hospital exercises the identical event types, payload validation and acknowledgements.

## 7. The integration gateway

The gateway is a reusable component of the `hms` role (the client side) and of the `central` role (the hub side).

| Concern | Design |
|---|---|
| Transport | HTTPS only. Plain HTTP is refused. |
| Service authentication | **OAuth 2.0 client credentials**: `POST /integration/v1/oauth/token` with `grant_type=client_credentials`, returns a short-lived bearer token (10 minutes) restricted to the connection's scopes and bound to one organization. Credentials are `client_secret` first; **`private_key_jwt` (RFC 7523)** for enterprise connections so no shared secret exists. |
| Mutual TLS | Optional per connection (`mtls_required`). The TLS-terminating proxy validates the client certificate and passes its fingerprint in a header accepted only from trusted proxies; the hub compares it with the stored fingerprint. Used for enterprise and private-link deployments. |
| Signed webhooks | `Salora-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, t + "." + raw body)>`, plus `Salora-Event-Id`. Receivers recompute over the raw body and compare in constant time. |
| Replay protection | A signed request older than 5 minutes is refused; an event id already seen on the connection is acknowledged as a duplicate and not processed again. Bearer tokens are short-lived and bound to a connection; refresh tokens do not exist. |
| Idempotency | Every state-changing request carries `Idempotency-Key`; the first result is stored and returned for a retry with the same key and body; the same key with a different body is `409`. Events are idempotent by `event_id`. |
| Scoped permissions | `profile:write`, `catalogue:write`, `availability:write`, `bookings:read`, `bookings:write`, `payments:write`, `notifications:write`, `health:write`, `events:read`. A token carries only the scopes granted to the connection; each endpoint requires one. |
| Credential rotation | A connection holds up to two valid credentials (`active` and `next`). Rotation: create `next`, switch the client, retire `active` after a configurable overlap. Secrets are shown once at creation and stored only as hashes; webhook signing secrets are stored encrypted because the hub must sign with them. |
| Rate limiting | Per connection and per endpoint class, with `Retry-After`. Limits protect the hub from a misbehaving client and a hospital from an event flood. |
| Request validation | Strict schemas per event type and version; unknown fields are rejected on write endpoints, and published fields are filtered through allow-lists. |
| Integration logs | `integration_delivery_logs` records each attempt (status, duration, error class); request bodies are never logged. Personal data is excluded from logs by construction (only identifiers and sizes). |
| Retry | Exponential backoff with jitter (1 min doubling to 1 h) for up to 24 hours, then the event is dead-lettered into `integration_conflicts` for a person to review. Retries reuse the same event id and idempotency key. |
| Monitoring | Hospital deployments send a heartbeat every minute (version, time, queue depth). The hub marks a connection `degraded` after 5 minutes and `offline` after 15; both are visible to hospital and platform administrators, and an offline hospital is shown to the public as not taking online requests. |

### 7.1 The transactional outbox

Events that must reach the other side (profile changes, availability, booking decisions) are written to `integration_events` **in the same database transaction as the change that caused them**. A dispatcher reads pending rows and delivers them by the connection's path. A crash between "change committed" and "delivery attempted" therefore loses nothing: the row is still pending. The receiving side records the `event_id` before processing (an inbox using the same table, `direction = inbound`), so processing is exactly-once in effect even though delivery is at-least-once.

### 7.2 Reconnection

Each stream (profile, catalogue, availability, bookings) has a checkpoint (`integration_sync_checkpoints`: the last acknowledged sequence). After a disconnection the connector resumes from the checkpoint; if events were pruned, the hospital performs a full re-publication of its authorized data (idempotent, versioned) and the hub reconciles. Disagreements that cannot be resolved automatically are recorded in `integration_conflicts`.

## 8. Booking synchronization (summary; the diagrams are in `INTEGRATION_SEQUENCES.md`)

1. The visitor sees published availability **hints** (marked with `as_of`; never presented as confirmation).
2. The visitor submits a request (name, phone, service, preferred time, consent). The hub stores it (encrypted; personal details are erased on the existing retention schedule) and writes an outbound event to the hospital's connection. The visitor immediately receives a reference.
3. The hospital deployment receives the event (pull or push) and acknowledges receipt, then validates it against its **authoritative** scheduler: does the slot or window exist, is the provider available, is the service offered.
4. The hospital either **accepts** (creating a booking or a provisional appointment in its scheduler and returning the confirmed time and its own reference) or **rejects** (a reason code and a public message), or **proposes** another time.
5. The decision travels back as an event to the hub, which updates the request, appends to the **status history** and updates the visitor-facing status.
6. The visitor is notified. A notification provider (SMS or email) is a vendor integration that does not exist yet; until one is configured the status page is the channel, and this document does not claim notification works.
7. Cancellations and changes follow the same path in either direction.
8. A request that is not delivered within 14 days, or is not decided in the hospital's configured window, expires visibly.

Stale marketplace availability is never final: step 3 always runs, and a request can be rejected even when a slot looked open.

## 9. Database additions

Principle: reuse before adding. `organizations`, `organization_settings`, `subscription_plans`, `subscriptions`, `organization_modules`, `facilities`, `audit_logs`, `access_grants` and `booking_requests` stay as they are; the table below is only what is new or renamed.

| Table | Purpose | Key relationships and constraints |
|---|---|---|
| `deployment_instances` | One row per running deployment (the shared cloud is one instance with many organizations; a dedicated or on-prem install is one instance per hospital) | `model` (`shared_saas`, `dedicated_cloud`, `on_premises`); `region`; `software_version`; `last_seen_at`; `status`. `organizations.deployment_instance_id` references it (nullable until backfilled; many organizations per shared instance, exactly one for dedicated and on-prem, enforced by a check in the service layer and a test). |
| `deployment_environments` | Environments of an instance: production, staging, training | FK to the instance; `kind`; `base_url`; `api_base_url`; `version`; `status`. Unique (`instance`, `kind`). Holds no secrets and no database credentials, only a non-secret `database_ref`. |
| `tenant_domains` (renames `organization_domains`) | Hostnames of an organization | `organization_id` (composite-FK convention), optional `facility_id` (composite FK to the same organization), `environment_id`; `hostname` globally unique after normalization; `purpose`; `is_primary` with a unique index on (`organization_id`, `purpose`) where primary; `status`; `verification_token_hash`, `ownership_verified_at`, `routing_verified_at`; `certificate_mode`, `certificate_status`, `certificate_expires_at`, `last_checked_at`; `activated_at`, `suspended_at`, `released_after`. |
| `integration_connections` | A hospital deployment's authenticated link to the hub | `organization_id`, `environment_id`; `transport` (`in_process`, `pull_connector`, `push_webhook`); `status` (`pending`, `active`, `degraded`, `offline`, `suspended`, `revoked`); `scopes` (json); `mtls_required`, `client_cert_fingerprint`; `endpoint_url` for push; `last_heartbeat_at`, `last_success_at`, `software_version`. Unique (`organization_id`, `environment_id`, `transport`). |
| `integration_credentials` | Credentials of a connection | FK to the connection; `kind` (`client_secret`, `public_key`, `webhook_secret`); `key_id`; `secret_hash` or `public_key` (webhook secrets encrypted); `status` (`active`, `next`, `retired`); `expires_at`, `rotated_at`, `last_used_at`. At most one `active` and one `next` per (`connection`, `kind`) (unique partial index). |
| `integration_events` | The transactional outbox and inbox | FK to the connection; `direction`; `event_id` (uuid) unique per (`connection`, `direction`); a monotonically increasing `sequence` for cursors; `type`, `schema_version`; `aggregate_type`, `aggregate_id`; `payload` (encrypted json); `status` (`pending`, `delivered`, `acknowledged`, `failed`, `dead`, `expired`); `attempts`, `next_attempt_at`, `acknowledged_at`; `idempotency_key`. Append-mostly: status and attempts change, the payload and identity never do (a trigger, as for other append-only tables). |
| `integration_webhooks` | A push endpoint and its subscriptions | FK to the connection and to the signing credential; `url` (https only); `event_types` (json); `status`; `last_delivery_at`. |
| `integration_delivery_logs` | One row per delivery attempt | FK to the event; `attempt`; `http_status`; `duration_ms`; `error_class`; `response_excerpt` (never personal data). Append-only. |
| `integration_sync_checkpoints` | Where each stream has reached | FK to the connection; `stream`; `last_acked_sequence`; `last_success_at`; `last_full_sync_at`; `state_hash`. Unique (`connection`, `stream`). |
| `integration_conflicts` | Anything a person must decide | FK to the connection and optionally the event; `kind` (`availability_changed`, `version_mismatch`, `duplicate_booking`, `dead_letter`, `identity_mismatch`); minimal `local_summary` and `remote_summary`; `status` (`open`, `resolved`); `resolved_by`, `resolution_note`. |
| `provider_public_profiles` | The published, public profile of a provider, wherever it is hosted | `connection_id` (null for providers published through the in-process transport, which still carry their organization); `public_slug` unique; allow-listed fields (name, kind, location, contact, hours, insurers, emergency flag, doctors with per-doctor consent); `status` (`draft`, `pending_review`, `published`, `rejected`, `suspended`); `verified`; `version` (increasing, for conflict detection); `published_at`; `source_updated_at`. Review is a platform decision made here. |
| `provider_service_publications` | Services, tests, diagnostics and pharmacy services a provider chose to publish | FK to the public profile; `external_id` (the hospital's own id, unique per profile and kind); `kind` (`service`, `lab_test`, `diagnostic`, `pharmacy`, `department`, `doctor`, `insurer`); name, category, description, `price_from_minor`, preparation and turnaround where the kind has them; `details` (json, validated per kind: a doctor's allow-listed fields and `consent_recorded`, a department's hours); `availability_hint` (json: coarse windows with `as_of`); `is_active`; `version`. Unique (`profile`, `kind`, `external_id`). One table holds every published catalogue item so the requested table set stays small; the kind decides which columns apply. |
| `booking_request_history` | Status history of a marketplace booking | FK to `booking_requests`; `status`, `source` (`hub`, `hospital`, `visitor`, `system`), `reason_code`, `public_message`, `event_id`, `occurred_at`. Append-only. |

**Existing public data.** Today the public API reads `marketplace_profiles`, `marketplace_services`, `marketplace_providers` and `marketplace_medicines` for shared-SaaS organizations. The proposed end state: those tables remain the *editing* surface for shared-SaaS organizations, and **every** provider, hosted anywhere, appears to the public through `provider_public_profiles` and `provider_service_publications`; a shared-SaaS organization publishes into them through the in-process transport. The public API then reads one place. Migration path: build the new tables and publication pipeline, project existing listings into them, switch the public API once the projection is verified to return identical results, then retire direct reads. Until the switch, both paths must pass the same public-API tests.

**A hospital that only joins the marketplace** needs no HMS modules: an organization on a `marketplace` plan holds only the core modules plus `marketplace`; it publishes through the portal profile editor or an API connection, and receives booking requests through the same events (shown in a lightweight inbox, not the full scheduling module).

## 10. Commercial packages

The existing plans are `starter`, `professional` and `enterprise` (prices are deliberate zero placeholders: pricing is a commercial decision). The requirement names **Standard, Professional and Enterprise**. Proposal (decision 6, section 14): keep the stored codes, show `starter` as "Standard", and add a separate **Marketplace listing** plan (core modules plus `marketplace`, no HMS) so joining the marketplace never requires the full HMS.

| Capability | Marketplace listing | Standard | Professional | Enterprise |
|---|---|---|---|---|
| Shared SaaS | yes | yes | yes | yes |
| Dedicated cloud | no | no | optional | yes |
| On-premises | no | no | optional | yes |
| Custom domains | 1 | 1 | up to 5 | unlimited |
| Custom branding | name and logo | name and logo | yes | yes |
| Marketplace publication | yes | yes | yes | yes |
| Availability and booking sync | requests inbox | yes | yes | yes |
| Webhooks, mTLS, private connectivity, `private_key_jwt` | no | no | webhooks | all |

Entitlements are checked server-side from the subscription (as modules are today). **Built:** `subscription_plans.entitlements` (seeded from `Entitlements::PACKAGES`) with per-subscription overrides, fail-closed when there is no active or trialing subscription. Enforced today: custom domains, deployment model on assignment, webhooks, mTLS and `private_key_jwt`, brand colours. The "requests inbox" distinction for the Marketplace plan is not enforced, and `limits` (facilities, users) are stored but not enforced by this work.

## 11. Data ownership, isolation, export and migration

- **The hospital owns its clinical records.** The hub never receives a patient record. The only personal data the hub holds is what a visitor typed into a booking request and what the hospital published about itself; both follow the existing minimization and retention rules (encrypted at rest, erased after the retention period).
- **Cross-tenant isolation** continues to rest on the authenticated principal and the tenant scope. New tables follow the same conventions (organization id with composite foreign keys; fail-closed scope). A connection is bound to exactly one organization; a token for one connection can never read or write another's events, profile or checkpoints (tested with two connections).
- **Additional clinical information** (for example a referral between hospitals) is **out of the marketplace** and needs an explicit authorization recorded by both parties, a purpose, an expiry and a secure exchange that is its own design (a later phase). Nothing in this phase sends clinical data.
- **Export, retention, backup and migration.** A tenant export (all the organization's rows with their relationships, plus attachments, in a documented portable format) is required to move an organization between models (shared to dedicated to on-premises and back) and to satisfy enterprise contracts. **Built 2026-12-14** as `tenant:export` / `tenant:import` (JSON lines per table, manifest with row counts and checksums; see `MIGRATION_RUNBOOK.md` for what travels and what does not). Backup and restore for shared and dedicated deployments follow `DEPLOYMENT_GUIDE.md`; for on-premises they are the hospital's responsibility, with a documented restore drill. A migration between models is a runbook that uses the export, a freeze window, an integrity comparison (row counts and checksums per table) and a reconnection of the integration connection; it is **proposed and untested**.
- **Retention** of integration logs and events is configurable (default: events 30 days after acknowledgement, delivery logs 90 days); clinical retention belongs to the hospital.

## 12. Versioning, upgrades and supportability

- **API versioning.** `/integration/v1` is stable within a major version: additive changes only; breaking changes go to `/integration/v2` with both served for at least 12 months. Event types carry `schema_version`; consumers ignore unknown optional fields.
- **Software version window.** Each hospital deployment reports its version in the heartbeat. The hub declares a minimum supported version and warns, then restricts non-essential scopes, for deployments beyond the window. On-premises hospitals can therefore upgrade at their own pace within a published window.
- **Support access.** Salora staff reach a tenant's data only through the existing time-limited, justified, approved, audited access grants (**built**); this applies to dedicated and on-premises deployments too, where it additionally requires the hospital's enablement of a support channel.
- **Configuration drift** between deployments is detected from the heartbeat (version, enabled roles, schema version) and shown on the platform screens.

## 13. What each requirement needs and how it will be proven

| Requirement | Mechanism | Proof (named in `TESTING_STRATEGY.md`) |
|---|---|---|
| Several hospitals on different custom domains | `tenant_domains`, host routing | D1, D2 |
| Domain ownership and routing verified before activation | Lifecycle (5.2) | D3, D4, D5 |
| An unverified Host or client-supplied tenant is never trusted | Section 5.3 | D6, X1, X2 |
| SSL provisioning and renewal monitoring | Section 5.4 | D7, D8 (provider and monitor against local fakes; real issuance **not verified** until a staging domain) |
| Cross-tenant access prevention | Existing scope plus new tables | X1 to X4 |
| Booking synchronization, duplicates, recovery | Outbox, inbox, acknowledgements | B1 to B8 |
| Offline hospital and reconnection | Heartbeat, checkpoints, expiry | R1 to R5 |
| On-prem connector connectivity | Outbound connector against a separate instance | C1 to C4 |
| Dedicated deployment | A second instance with its own database in the test harness | E1, E2 |
| Public endpoints expose no private data | Allow-lists, key-set tests | P1, P2 |

## 14. Open decisions (these need an answer before implementation)

Defaults are proposed so work can start, but each changes real work if you decide otherwise.

1. **One codebase with roles (`hms`, `central`)**: proposed. The alternative (a separate central application) is the fork the requirement rules out.
2. **Certificate provider for shared SaaS custom domains**: proposed ACME edge with on-demand TLS behind the `CertificateProvider` contract, plus a manual mode. A commercial CDN's custom-hostname product is the alternative. No provider is integrated today and none will be claimed until a staging domain proves it.
3. **Where the administration screens live.** There is no web administration portal today; the staff app is a mobile Flutter app. "Hospital administration portal" and "platform administrator screens" need DNS instructions, certificate status and sync histories, which suit a desktop browser. Proposed: a new Next.js administration portal (`admin-web`) for hospital and platform administrators, backed by new admin API endpoints; the Flutter app gets only a read-only connection status. Alternative: build them in Flutter.
4. **Notification provider** (SMS and email to the patient): a vendor decision. Until one is chosen the notification event exists in the contract, and nothing claims to notify.
5. **Service authentication strength.** Proposed: `client_secret` first, `private_key_jwt` and optional mTLS for Enterprise.
6. **Plan names and the marketplace-only plan** (section 10): rename the display of `starter` to Standard and add a Marketplace listing plan.
7. **Does a confirmed marketplace booking create a patient at the hospital?** Proposed: no. It creates a *booking* (appointment request) linked to the contact details; staff register or link the patient in the normal flow, so the marketplace can never create patient records.
8. **Legal position.** The Nigeria Data Protection Act 2023 is a design reference only. Controller and processor roles between the marketplace operator, hospitals and the hosting provider, and any cross-border transfer questions, need legal review and are not decided here. Nothing in this design claims compliance.
9. **Availability granularity** a provider may publish: none, day level, or time-window level (proposed default: day level, with hospital opt-in to windows).

## 15. Risks

| Risk | Mitigation |
|---|---|
| A hostname is taken over by another tenant after a domain lapses | Cooling-off before release; ownership re-verified periodically; certificate monitor flags unexpected routing |
| The marketplace shows availability that is gone | Availability is a hint with `as_of`; the hospital scheduler decides; rejection is normal |
| One bad hospital floods the hub | Per-connection rate limits, event size limits, backoff |
| A hospital's server is offline when a request arrives | Events wait (pull) or retry (push) up to 14 days, the visitor can see the status, the hospital shows as offline publicly after 15 minutes without a heartbeat |
| Credential theft | Short-lived tokens, rotation with overlap, scoped credentials, optional mTLS, revocation that takes effect on the next request |
| Schema drift between deployment versions | Versioned events, minimum-version policy, heartbeat reporting |
| Shared-SaaS and remote paths diverge | One contract, in-process transport, conformance tests run on every transport |
| Scope: this is a very large body of work | Phased delivery (section 16); each phase ships tested and independently useful |

## 16. Proposed delivery phases

Each phase ends with its tests passing and the documents updated. Real DNS and certificate issuance are verified in staging only.

1. **Foundations. BUILT 2026-12-13 (tests pass with fakes and a local TLS server; real DNS and ACME not verified).** `deployment_instances`, `deployment_environments`, `tenant_domains` (rename), roles configuration, host trust and candidate-tenant resolution (not authorization), domain lifecycle with fake resolver, certificate monitor, admin API.
2. **Gateway core. BUILT 2026-12-13 for authentication, scopes, idempotency, rate limits, signing, outbox/inbox, pull, push, in-process, retry, dead-letter, heartbeat and the admin API; tested with fakes (no real receiver, no network). Not built here: the separate-process connector (phase 5), publication and booking endpoints (phases 3 and 4).** Connections, credentials, OAuth client-credentials token endpoint, scopes, signing, replay protection, idempotency, events (outbox/inbox), dispatcher with retry, delivery logs, heartbeat and health, in-process transport, conformance tests.
3. **Publication. BUILT 2026-12-13 in part: the two tables, the ingest endpoints, review, and the public API reading published providers together with local listings (one ordered, paged list). NOT done: projecting the existing shared-cloud `marketplace_*` listings into the new tables and retiring direct reads; those listings are still edited and read where they always were, so both paths are live.** `provider_public_profiles`, `provider_service_publications`, authorization of fields, review, public API switch-over with identical results.
4. **Booking synchronization. BUILT 2026-12-13 for external providers over pull, push and the in-process event path: request, hospital decision (accept, reject, propose), hospital status changes, visitor cancellation, expiry, history, retention, offline catch-up; tested with fakes. Not built: payment status, notifications, reschedule, and booking requests for providers that publish through the in-process transport; requests to local (shared-cloud) listings still use `booking_requests` and have no history rows.** The full flow of section 8 across in-process and webhook transports, history, expiry.
5. **Outbound connector and dedicated deployment. BUILT 2026-12-13 in part: the connector (`connector:run`, `connector:publish`, `connector:decide`), the hospital-side local tables, and a harness that runs two real application processes with separate databases over real HTTP (booking flow, offline catch-up in order, lost acknowledgement without a repeated decision, hub outage, bad credentials). NOT done: TLS between the instances, a real network, a real hospital scheduler (a stand-in decides in the test; the shipped handler never decides by itself), the full conformance suite on the dedicated instance, an on-premises installer and runbook, VPN, and any staff screen for the hospital inbox.** The connector command, the second-instance test harness, reconnection and catch-up, disconnection tests.
6. **Administration interfaces. BUILT 2026-12-14 in part: the Next.js portal `admin-web` with sign-in (including the second step), hospital screens (connection health, events, credentials, webhook, conflicts, deployment and domains with DNS instructions) and platform screens (connections with create/scopes/suspend/reinstate/revoke, provider profile review, domains, deployments). Checked by unit tests and by driving the built portal against a scratch backend in a browser pane. NOT done: a hospital screen for the booking inbox and decisions, platform screens for packages (phase 7), screens for the on-premises connector, multi-organization switching for people who belong to several hospitals (the first active membership is used), automated browser end-to-end tests, an accessibility audit, a deployed instance.** Hospital "Deployment & Integrations" and the platform screens (decision 3).
7. **Packages and entitlements, tenant export and the migration runbook. BUILT 2026-12-14 in part: five checked allowances per package (custom domains, deployment models, webhooks, client certificates and signed assertions, brand colours) read from the subscription's plan and per-contract overrides, failing closed; the Marketplace listing plan; `tenant:export` and `tenant:import` with checksums, a dry run and refusals (different key, different release, existing organization or accounts); `documentation/MIGRATION_RUNBOOK.md`; package screens in `admin-web`. NOT done: any real migration between models (the runbook is untested on real infrastructure; the commands were tested SQLite to SQLite only), prices and billing for packages, the marketplace-plan limit of requests-only booking, usage limits for users and facilities (stored in the plan but not enforced here), automatic suspension on non-payment, an encrypted export format.**
