# API Specification (initial outline, Phase 0)

Base path `/api/v1`. The machine-readable OpenAPI document is generated from code starting in Phase 1; this file defines conventions and the endpoint map.

## Conventions

- **Auth**: `Authorization: Bearer <token>` (Sanctum). Public marketplace routes are unauthenticated and rate-limited.
- **Tenant**: derived from the token's user and active membership. Optional `X-Organization: <ulid>` selects among memberships the user holds; the server verifies it. Request bodies never carry authoritative `organization_id`.
- **Idempotency**: mutating booking, payment and sync endpoints require `Idempotency-Key`.
- **Success envelope**: `{ "data": ..., "meta": { "request_id": "...", "pagination": {...} } }`
- **Error envelope**: `{ "error": { "code": "validation_failed", "message": "...", "details": {...}, "request_id": "..." } }` with correct HTTP status (401, 403, 404, 409, 422, 429).
- **Pagination**: cursor-based by default (`?cursor=&limit=`).
- **Rate limits**: `auth` strict, `api` per user, `public` per IP, `booking` per user+provider.
- **Versioning**: breaking changes get `/api/v2`.
- **Audit**: every write, and reads of patient records, are logged with request id.

## Endpoint map

| Domain | Endpoints | Phase |
|---|---|---|
| Auth | `POST /auth/login`, `POST /auth/logout`, `GET /auth/me`, `POST /auth/refresh`, `POST /auth/mfa/enroll`, `POST /auth/mfa/verify`, `DELETE /auth/mfa`, `GET/DELETE /auth/sessions` | 1 |
| Organizations | `GET/POST /organizations`, `GET/PATCH /organizations/{id}`, `GET/POST /facilities`, `GET/PATCH /facilities/{id}`, `/departments` | 1 |
| Access | `/roles`, `/permissions`, `/users`, `/memberships`, `/access-grants`, `POST /break-glass` | 1 |
| Platform | `/platform/organizations`, `/platform/subscriptions`, `/platform/plans`, `/platform/modules` (platform guard only) | 1 |
| Audit | `GET /audit-logs` (permissioned, tenant-scoped) | 1 |
| Patients | `/patients`, `/patients/{id}`, `/patients/{id}/medical-history`, `/patients/{id}/documents`, `POST /patients/{id}/merge` | 2 |
| Appointments | `/appointments`, `/appointments/{id}`, `POST /appointments/{id}/confirm`, `.../cancel`, `.../reschedule`, `/queues` | 2 |
| Clinical | `/encounters`, `/clinical-notes` (+ `/sign`, `/amend`), `/diagnoses`, `/vital-signs`, `/referrals` | 3 |
| Laboratory | `/lab-tests`, `/lab-requests`, `/lab-results` | 4 |
| Pharmacy | `/medications`, `/prescriptions`, `/dispensations` | 5 |
| Finance | `/invoices`, `/payments`, `/refunds`, `POST /webhooks/payments/{gateway}` | 6 |
| Marketplace (public) | `/marketplace/providers`, `/hospitals`, `/doctors`, `/pharmacies`, `/laboratories`, `/diagnostic-centres`, `/ambulances`, `/home-healthcare`, `/telemedicine`, `/health-packages`, `/insurance`, `/search` | 8, 9 |
| Bookings | `/marketplace/bookings`, `.../{id}`, `.../{id}/confirm`, `.../{id}/cancel` | 8 |
| Sync | `POST /sync/push`, `GET /sync/pull`, `POST /sync/acknowledge`, `GET /sync/conflicts` | 10 |

## Phase 1 detail: auth

`POST /auth/login` body `{ email, password, device_name }`. Responses: `200 { data: { token, expires_at, requires_mfa } }`; if the user has MFA, the token is limited to the `mfa` ability until `POST /auth/mfa/verify` succeeds. `423` when locked out, `429` when rate limited. Failed attempts are logged in `login_logs` and increment the lockout counter.

`GET /auth/me` returns the user, memberships, and the effective permissions for the active organization.

## Public marketplace safety rules (enforced by tests)

- Responses come from marketplace projection tables only; no patient or encounter fields.
- Insurance fields are named `accepts_insurers` (acceptance) and `coverage` (only present when a plan-specific rule or authorization exists).
- Ambulance `availability` is `{ status: "unknown" | "available" | "unavailable", as_of }`; `unknown` is the default.
- Sponsored items carry `sponsored: true` and are listed in a separate or clearly labelled position.

## Phase 2 endpoints (implemented)

All tenant-scoped, rate limited, audited. Module gates: `patients`, `scheduling`.

| Endpoint | Notes |
|---|---|
| `GET /patients?q=` | Name tokens, `MRN-...`, phone (any format) or identifier (exact). Max 25 results; merged patients hidden. |
| `POST /patients` | `409 possible_duplicates` unless `confirm_not_duplicate=true`; `409 patient_already_exists` when an identifier matches (cannot be overridden). |
| `GET/PATCH /patients/{id}` | Identifiers masked without `patients.view_identifiers`. Reads are audited. |
| `POST /patients/{id}/merge` | Merges `source_patient_id` into `{id}`; needs `patients.merge` and a reason. |
| `GET /patients/{id}/medical-history`, `POST .../allergies`, `.../conditions`, `.../alerts`, `.../alerts/{a}/resolve` | `403` without permission, `404` without a care relationship; break-glass is read-only. |
| `POST .../contacts`, `.../addresses`, `.../guardians`, `.../consents`, `.../consents/{c}/revoke` | Administrative sub-records. |
| `GET/POST .../documents`, `GET .../documents/{d}` | PDF/JPEG/PNG up to 10 MB, content-sniffed, private disk, downloads audited. |
| `GET /patients/{id}/appointments` | Includes `meta.no_show_count`. |
| `GET/POST /doctor-schedules`, `POST /doctor-schedules/{id}/generate-slots`, `GET /slots` | Times are facility-local on input, UTC in storage. |
| `GET/POST /appointments`, `GET /appointments/{id}` | Body has `slot_id` (instant) **or** `preferred_at` + `facility_id` (request). `409 slot_unavailable`, `409 patient_double_booked`. |
| `POST /appointments/{id}/confirm | reschedule | cancel | no-show | check-in` | `422 invalid_transition` for illegal state changes. |
| `GET/POST /queues`, `GET /queues/{id}`, `POST /queues/{id}/walk-in`, `POST /queue-entries/{id}/{call|start|complete|leave}` | Board orders emergency, urgent, normal, then ticket number. |
| `GET/POST/DELETE /waiting-list` | A freed slot is *offered* to the first matching entry; never auto-booked. |

## Phase 3 endpoints (implemented)

Modules: `patients` + `clinical` (nursing endpoints also need `nursing`). Reads of clinical content are audited.

| Endpoint | Notes |
|---|---|
| `GET/POST /encounters`, `GET /encounters/{id}`, `POST /encounters/{id}/complete | cancel` | Lists carry metadata only. Completed/cancelled encounters accept no new documentation (`409 encounter_closed`). |
| `POST /encounters/{id}/notes`, `GET /clinical-notes/{id}`, `POST /clinical-notes/{id}/versions | sign | amend` | `versions` needs `base_version_no` (`409 stale_version`). A signed note only changes through `amend` (reason required). Nursing notes use `nursing.manage`. |
| `POST /encounters/{id}/vital-signs`, `GET /patients/{id}/vital-signs`, `POST /vital-signs/{id}/entered-in-error` | Implausible values are rejected; nothing is flagged normal/abnormal. |
| `GET /diagnoses?q=`, `POST /encounters/{id}/diagnoses`, `PATCH /encounter-diagnoses/{id}` | Catalogue code or free text. |
| `POST /encounters/{id}/prescriptions`, `GET /prescriptions/{id}`, `POST /prescriptions/{id}/cancel`, `GET /patients/{id}/prescriptions` | `409 allergy_conflict` (with `details.conflicts`) unless `allergy_override_reason` is given. |
| `POST /encounters/{id}/referrals`, `PATCH /referrals/{id}` | |
| `GET /patients/{id}/care-plans`, `POST /encounters/{id}/care-plans`, `POST /care-plans/{id}/tasks`, `POST /care-plan-tasks/{id}/finish` | Module `nursing`. |
| `POST /encounters/{id}/handovers` | Append-only SBAR summary. |
| `POST /prescription-items/{id}/administrations`, `POST /medication-administrations/{id}/correct`, `GET /patients/{id}/mar` | A correction is a new row (reason always required); the original is marked `superseded`. MAR and care plans are limited to the caller's facilities. |

Error codes: `stale_version`, `note_signed`, `not_signed`, `not_author`, `already_signed`, `encounter_closed`, `allergy_conflict`, `prescription_not_active`, `already_corrected`, `patient_inactive`.

## Phase 4 endpoints (implemented)

Modules: `patients` + `laboratory` / `radiology`. Orders can be placed from an encounter (facility taken from the encounter) or standalone with `facility_id` + `external_requester`.

### Laboratory

| Endpoint | Notes |
|---|---|
| `GET /lab-tests?q=`, `POST /lab-test-categories`, `POST /lab-tests`, `PATCH /lab-tests/{id}`, `POST /lab-tests/{id}/parameters`, `POST /lab-parameters/{id}/ranges` | Catalogue is per organization and managed with `lab-tests.manage`. Ranges are authored by the laboratory; none are bundled. |
| `GET/POST /lab-requests`, `GET /lab-requests/{id}`, `POST /lab-requests/{id}/cancel`, `GET /lab-requests/{id}/report` | Worklist sorts stat, urgent, routine. Non-lab roles see verified results only. The report lists verified tests only. |
| `POST /lab-requests/{id}/samples`, `POST /lab-samples/{id}/receive | reject`, `GET /lab-samples/{id}/events` | One tube per specimen type; accession `ACC-YYYYMMDD-NNNN`. |
| `POST /lab-request-items/{id}/results`, `POST /lab-request-items/{id}/verify`, `POST /lab-results/{id}/correct` | `409 sample_not_received`, `409 qc_required`, `409 qc_failed`, `403 second_person_required`, `422 incomplete_results`. |
| `GET /critical-results`, `POST /critical-results/{id}/acknowledge` | Acknowledgement note required. Non-lab roles get `pending_verification: true` and no value until the result is verified. |
| `GET/POST /lab-quality-controls` | Outcome computed from the acceptable range. |

### Radiology

| Endpoint | Notes |
|---|---|
| `GET/POST /imaging-services`, `PATCH /imaging-services/{id}` | |
| `GET/POST /imaging-requests`, `GET /imaging-requests/{id}`, `POST .../schedule | cancel | start-study` | `clinical_indication` required; `422 pregnancy_check_required` for ionising imaging of women aged 12-55 unless `pregnancy_checked=true`. |
| `POST /imaging-studies/{id}/complete`, `POST /imaging-studies/{id}/files`, `GET /imaging-files/{id}` | JPEG/PNG/PDF/DICOM up to 50 MB, content-sniffed, private disk. Ordering clinicians get images only after a final report. |
| `POST /imaging-studies/{id}/report`, `POST /imaging-reports/{id}/versions | finalise | amend` | Same discipline as clinical notes: `stale_version`, `report_final`, `not_final`, author-only finalisation, amendments with a reason. |
