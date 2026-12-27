# Implementation Roadmap

Each phase ends with: working code, passing tests, updated docs, and a short report (what was built, files, DB changes, tests run, unfinished items, how to run). The next phase starts only when the current one is stable.

| Phase | Scope | Exit criteria |
|---|---|---|
| 0 | Inspection, architecture, SRS, DB design, ERD, API outline, monorepo skeleton | Docs reviewed; open decisions answered |
| 1 | Platform foundation: Laravel scaffold, Docker dev stack, auth (Sanctum, MFA), multi-tenancy, organizations, facilities, departments, RBAC, audit log, subscriptions/modules, base API conventions, OpenAPI, design-system seed | Tenant-isolation, authz and audit tests green |
| 2 | Patients (identity, identifiers, contacts, consents, alerts, duplicate detection, merge), scheduling, queues | Merge and duplicate tests; slot-conflict tests |
| 3 | Encounters, EMR, versioned/signed notes, amendments, vitals, diagnoses (ICD-10), prescriptions, nursing | Signed notes cannot be overwritten; audit history tests |
| 4 | Laboratory (LIMS), radiology workflows | Result verification, critical alerts |
| 5 | Pharmacy, inventory ledger, procurement, batches/expiry | Ledger-derived balances, interaction/allergy alerts |
| 6 | Billing, payments (idempotent callbacks), refunds, double-entry ledger, insurance/claims | Duplicate-callback tests; ledger balances to zero |
| 7 | Admissions, wards/beds, emergency/triage, theatre, HR | Bed-allocation concurrency tests |
| 8 | Marketplace core: provider onboarding/verification, hospital/doctor/pharmacy/lab/diagnostic discovery, geo search, booking engine, reviews, Next.js public site | Double-booking concurrency tests; no-PHI endpoint tests |
| 9 | Ambulance, home care, telemedicine, health packages, insurance discovery | Emergency-availability honesty tests |
| 10 | Edge deployment, sync engine, conflict resolution, device management | Interrupted/duplicate sync recoverability tests |
| 11 | Hardening: security and load testing, CI/CD, monitoring, backup/restore drill, runbooks | Targets validated (p95, RPO/RTO) |

## Status (2026-12-13)

| Phase | State |
|---|---|
| 0 Architecture and documentation | Done |
| 1 Platform foundation | Done (backend). Not built: OpenAPI generation, organization branding settings, password reset and invitations, Flutter UI |
| 2 Patients, appointments, queues | Done (backend). Not built: appointment reminders (needs the notification module), contact/address editing |
| 3 Clinical records | Done (backend) |
| 4 Laboratory and radiology | Done (backend). Analyzer and PACS are contracts only |
| 5 Pharmacy, inventory, procurement | Done (backend). No interaction data bundled; returns and stock-take sessions not built |
| 6 Billing, payments, ledger, insurance | Done (backend). No payment provider or insurer connected; no tax, credit notes, deposits or period close |
| 7 Admissions, emergency, theatre, HR | Done (backend). No payroll, ward rounds, anaesthesia or implant tracking |
| 8 Marketplace core (Nigeria) | Done (backend API). No website, no OTP/CAPTCHA, no reviews or payments |
| 9 Marketplace services | Done (backend): medicine availability, service discovery. Telemedicine and ambulance are contracts only |
| Flutter staff app | The hospital workspace (updated 2026-12-27): patients, appointments with online bookings, queues, visits, vital signs, prescribing, laboratory, radiology, emergency, wards and hospital stays with medicines given, ward rounds and shift handovers, pharmacy, inventory with ordering, staff records with roster, leave and training, everybody's own work, counter sales, billing, insurance, referrals, reports, the operating theatre. Every department of the server has its screens now. What it does today is in `frontend/apps/staff_app/README.md` |
| 10 Offline sync | Server done and reviewed; Flutter client slice built (offline vital signs); verified by tests and a live end-to-end run, never on a phone |
| 11 Production readiness | Partial: headers, CORS, health, preflight, demo seed, CI file, security/deployment/testing docs. No load test, pen test or deployed environment |

Every completed phase passes its tests on both SQLite and MySQL 8.0.

## Phase 1 work breakdown

1. Repo skeleton, `.gitignore`, `.editorconfig`, Docker Compose (MySQL 8, Redis, MinIO, Mailpit).
2. Laravel 12 in `backend/`; modular structure; config via env; health endpoint.
3. Base API conventions: response envelope, error format, `/api/v1`, rate limiters, idempotency middleware, request-id logging.
4. Identity: users, Sanctum tokens, refresh rotation, TOTP MFA, lockout, login logs, sessions.
5. Tenancy: organizations, memberships, `BelongsToTenant` trait, tenant resolver middleware.
6. Facilities, departments, services, operating hours.
7. RBAC: Spatie teams, seeded role/permission catalogue, facility/department scoping policies.
8. Platform: subscription plans, subscriptions, modules, organization_modules, module-gating middleware.
9. Audit: hash-chained logger, model observer, read-audit helper, access grants and break-glass.
10. Tests: isolation, authz matrix, audit integrity, auth flows.
11. OpenAPI generation; docs update.

## Risks

- **Scope**: this is multi-year work for a team. The phased plan is the mitigation; each phase is shippable on its own.
- **Regulatory**: NDPA 2023, professional licensing (MDCN, PCN, MLSCN) and telemedicine rules need legal review. The software provides controls, not compliance.
- **Patient safety**: drug interaction data, critical results and emergency flows need clinical review and licensed reference datasets (e.g. drug interaction databases are commercial).
- **Third-party dependencies**: payment, SMS, video, insurer APIs need vendor accounts; none are assumed to be operational.
- **Local environment**: PHP 8.2 vs the 8.3 preference; Redis absent locally (use Docker).
- **Data seeding**: marketplace demo data must be flagged `is_demo` and excluded from production.


## Phase 12 (proposed): private domains, independent hosting and central marketplace integration

Design is written: `DEPLOYMENT_ARCHITECTURE.md`, `INTEGRATION_API.md`, `INTEGRATION_SEQUENCES.md`, the test plan in `TESTING_STRATEGY.md`. **No implementation has started and the open decisions in `DEPLOYMENT_ARCHITECTURE.md` section 14 are unanswered.** Delivery phases (section 16 of that document): 1 foundations (instances, environments, domains, host routing, certificate monitor), 2 gateway core, 3 publication, 4 booking synchronization, 5 outbound connector and dedicated deployment, 6 administration interfaces, 7 packages, entitlements, tenant export and migration.