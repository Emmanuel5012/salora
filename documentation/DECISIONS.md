# Architecture Decisions and Open Questions

Format: ADR-style, newest at the bottom. "Needs approval" items block Phase 1 coding only where noted.

## Environment findings (2026-12-12)

| Tool | Found | Impact |
|---|---|---|
| PHP | 8.2.12 (XAMPP, ZTS) | Spec prefers 8.3+. Laravel 12 supports 8.2. Docker images will use PHP 8.3. |
| Composer | 2.7.8 | OK |
| Node / npm | 22.17 / 11.17 | OK for Next.js |
| Flutter / Dart | installed (`C:\flutter`) | Version check slow; verify before Flutter phase |
| Docker | 27.1.1 | Use for MySQL, Redis, MinIO, Mailpit |
| MySQL | 8.0.42 local, service **stopped** | Prefer the Docker MySQL so versions match CI |
| Redis | not installed locally | Run in Docker |
| PHP extensions | present: bcmath, curl, fileinfo, mbstring, openssl, pdo_mysql, zip. Missing: intl, gd, redis, sodium | Not blocking for Laravel; `redis` and `sodium` are expected in the Docker image |

## ADR-001 Modular monolith, Laravel 12

Laravel 12 is chosen because it runs on the local PHP 8.2 and on PHP 8.3 in Docker. Modules under `app/Modules`. Revisit when upgrading to a newer Laravel major.

## ADR-002 Repository layout

The existing folder `Salora` is the monorepo root (no extra `healthcare-platform/` wrapper): `backend/`, `frontend/`, `marketplace-web/`, `infrastructure/`, `documentation/`, `tests/`.

## ADR-003 Identifiers

ULID (26-char, sortable) as primary key for tenant-owned and offline-capable tables, so edge devices can generate IDs without coordination. Reference/catalogue tables may use bigint. Human-facing numbers (MRN, invoice no.) are separate columns generated per facility with a sequence table.

## ADR-004 Tenancy

Shared schema with `organization_id`; resolved from authenticated membership only. Dedicated-DB enterprise option is behind a connection resolver, not implemented until Phase 11.

## ADR-005 Permissions

Spatie Laravel Permission with teams (team = organization). Platform staff use a separate guard. Facility/department/care-relationship scoping is policy logic on top of Spatie.

## ADR-006 Money

Integer minor units plus currency code. NGN default. Double-entry ledger tables are append-only; corrections are reversing entries.

## ADR-007 Audit

Hash-chained `audit_logs`. Reads of patient records are audited too (needed for NDPA accountability and break-glass review).

## ADR-008 Public marketplace data

Public API reads only from marketplace projection tables. It never joins into clinical tables.

## ADR-009 State management (Flutter)

Riverpod, with a generated OpenAPI client.

---

## Decisions that need your approval

1. **Laravel 12 on PHP 8.2 locally.** The spec says PHP 8.3+. I propose Laravel 12 now and PHP 8.3 in Docker. Alternative: you upgrade local PHP first. *Recommendation: proceed with Laravel 12.*
2. **Use Docker for MySQL and Redis** instead of the local MySQL 8.0.42 service. *Recommendation: yes.*
3. **Video infrastructure for telemedicine** (Phase 9): Twilio Video, Agora, Daily, Jitsi self-hosted, or Amazon Chime SDK. Affects cost and privacy posture. Not needed until Phase 9.
4. **Payment gateway**: Paystack and/or Flutterwave for NGN. Affects Phase 6 and the booking engine. Not needed until Phase 6.
5. **Map provider** for the marketplace: Google Maps, Mapbox, or OpenStreetMap-based. Abstracted behind an interface, so the first choice is reversible.
6. **Hosting target**: AWS region and whether Nigerian data-residency is required for patient data (NDPA cross-border transfer rules). Affects Phase 11 and the architecture of backups.
7. **Scope of "begin Phase 1"**: backend-first (Laravel foundation, tenancy, auth, RBAC, audit, tests) before any Flutter UI. *Recommendation: yes, backend first.*

## Phase 3 decisions (made autonomously, easy to reverse)

- **ADR-010 Signing model.** Only a note's author signs it. A signed note changes only through a signed amendment with a reason; the original text always remains. Co-signing/countersigning (e.g. consultant signs a resident's note) is a later extension.
- **ADR-011 Encounter-level access.** Clinical access is decided per encounter facility, not per patient: a doctor at facility A cannot read facility B's visit records even if both treat the same patient. Break-glass is the only cross-facility path and is read-only.
- **ADR-012 No automated clinical flagging.** Vital signs are validated for plausibility only. Reference ranges and early-warning scores need clinically validated, age-specific rules supplied by the hospital's clinical governance; they are not invented here.
- **ADR-013 Allergy screening is name-based.** It cannot detect drug-class cross-reactivity or interactions; that needs a licensed drug database (Phase 5). A clear result means "no recorded allergen matches the name", never "safe".
- **ADR-014 ICD-10 data.** Only a small starter sample is bundled; the full classification must be imported from the official WHO release.
- **ADR-015 Administrators and clinical content.** The Hospital Administrator template excludes clinical read/write permissions (least privilege). The Organization Owner role still holds every permission by design and should be assigned to non-clinical owners or split in a later hardening pass.

## Phase 4 decisions (made autonomously, easy to reverse)

- **ADR-016 Reference ranges belong to the laboratory.** The system ships none. A numeric result with no configured range is `unflagged`, never `normal`. Critical limits drive the critical-result alert.
- **ADR-017 Clinicians see verified results only.** An unverified or corrected-but-not-reverified result is hidden from ordering clinicians (lab staff see everything). This trades speed for safety: nobody acts on a number nobody has checked.
- **ADR-018 Second-person verification.** The person who entered a result cannot verify it. `salora.lab.require_second_person` can be switched off by policy for single-scientist laboratories.
- **ADR-019 QC gate.** Patient results need a PASSING quality-control run for the parameter at the facility within `salora.lab.qc_max_age_hours` (default 24). A failed latest run always blocks; a missing or stale run blocks unless `qc_required` is switched off. A new laboratory must therefore record QC before its first patient result. Westgard multi-rule analysis is not implemented; QC is a pass/fail range check.
- **ADR-020 Critical-result delivery.** Alerts are recorded and listed; they must be acknowledged. Until the lab verifies the result, non-lab roles see only that a critical result exists (no value, parameter or result id). Pushing them to phones/SMS needs the notification module and vendor accounts (not built). Until then a clinician must open the list.
- **ADR-021 Pregnancy checkpoint.** For ionising modalities and women aged 12-55 the requester must tick a confirmation. It is a documented acknowledgement, not a clinical decision.
- **ADR-022 Draft radiology reports are invisible to ordering clinicians.** They see only the newest signed version. Preliminary ("wet") reads would need an explicit, separate workflow.
- **ADR-023 Integrations are contracts.** `AnalyzerAdapter` and `PacsAdapter` define the boundary; nothing is connected, and results from a future analyzer must enter as unverified.
- **Not yet built in Phase 4:** laboratory reports as PDF, outsourced/referral laboratories between facilities, add-on tests on an existing sample, Westgard QC rules, imaging DICOM viewer, radiology appointment slots (scheduling is a timestamp, not slot-based).

## Independent security review of Phases 3-4 (fixed)

A separate reviewer read the Phase 3-4 code. Verified and fixed:

- Nursing reads (MAR, care plans) leaked across facilities for a patient treated at several facilities: now limited to encounters at the caller's facilities (organization-wide roles and break-glass see all).
- Unverified critical values were visible to clinicians through the alert list: now redacted until verified (ADR-020).
- "Passing QC" was not required, only "no failed QC": now required within a window (ADR-019).
- Check-then-insert races on result and MAR corrections: the item/original row is locked and unique indexes on `lab_results.supersedes_id` and `medication_administrations.corrects_id` are the database backstop.
- Concurrent radiology study/report creation returned 500: now 409.
- Images could be added after a final report: refused once a report exists; uploads are audited.
- PHI in the audit log (allergen details, free-text rejection reasons, requester names, indication flags): removed.
- MAR corrections now always need a reason; witnesses, assignees, handover targets and attending clinicians must be active staff at the encounter's facility (witnesses must hold `nursing.manage`).
- Vital-sign `recorded_at`: an explicit null no longer causes a 500; back-dating is limited to 7 days.

Left as designed: **any radiologist with `radiology.report` can amend another radiologist's final report** (as with clinical notes, the reason, signer and full history are recorded). Tighten to author-or-supervisor if your governance requires it.
