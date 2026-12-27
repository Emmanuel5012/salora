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

`GET /auth/me` returns the user, memberships, and for each membership the effective `permissions` and the `modules` the organization can use today. A client shows only what is in both; the server checks both on every call.

`POST /auth/password/forgot` body `{ email }` answers `202` with the same message for every address and emails a one-time code (30 minutes) to a real account; `429` when asked too often. `POST /auth/password/reset` body `{ email, code, password, password_confirmation }` sets the password (also how an invited person sets their first one): `200`, or `422 invalid_code` for any wrong, used, expired or exhausted code, or `422 validation_failed` for a weak password (which does not use up the code). It ends every signed-in session of that person. `POST /users/{membershipId}/invite` (`users.manage`) sends a new invitation code (72 hours) to someone who has not set a password yet; `422` for someone who has. Adding a person with `POST /users` and no password sends the invitation automatically.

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
| `GET/POST /appointments`, `GET /appointments/{id}` | Body has `slot_id` (instant) **or** `preferred_at` + `facility_id` (request). `409 slot_unavailable`, `409 patient_double_booked`. Each row of the list carries a `patient` card (`id`, `mrn`, `name`, `date_of_birth`, `sex`) for staff who may view patients, and `null` otherwise. Time filters (`from`, `to`) are compared as text, so send `YYYY-MM-DD HH:MM:SS` in UTC. |
| `GET /appointments/online` | `appointments.view`. Set times that patients booked online and that are not appointments yet, soonest first, from a day ago, at most 200, only of the caller's facilities. `status`: `unpaid`, `new` or `confirmed` (the patient record is not chosen yet). `name` and `note` need `patients.view` or `marketplace.manage`. `phone`, `date_of_birth`, `sex`, `price_minor` and `paid` are sent only with `appointments.manage` or `marketplace.manage`. Answer with the `/marketplace/booking-requests/{id}` calls. |
| `POST /appointments/{id}/confirm | reschedule | cancel | no-show | check-in` | `422 invalid_transition` for illegal state changes. `reschedule` needs `slot_id` and `reason`; also `422 same_slot`, `already_started`, `reschedule_limit`, `409 slot_unavailable`. |
| `GET/POST /queues`, `GET /queues/{id}`, `POST /queues/{id}/walk-in`, `POST /queue-entries/{id}/{call|start|complete|leave}` | Board orders emergency, urgent, normal, then ticket number. |
| `GET/POST/DELETE /waiting-list` | A freed slot is *offered* to the first matching entry; never auto-booked. |

## Phase 3 endpoints (implemented)

Modules: `patients` + `clinical` (nursing endpoints also need `nursing`). Reads of clinical content are audited.

| Endpoint | Notes |
|---|---|
| `GET/POST /encounters`, `GET /encounters/{id}`, `POST /encounters/{id}/complete | cancel` | Lists carry metadata only. Completed/cancelled encounters accept no new documentation (`409 encounter_closed`). |
| `POST /encounters/{id}/notes`, `GET /clinical-notes/{id}`, `POST /clinical-notes/{id}/versions | sign | amend` | `versions` needs `base_version_no` (`409 stale_version`). A signed note only changes through `amend` (reason required). Nursing notes use `nursing.manage`. |
| `POST /encounters/{id}/vital-signs`, `GET /patients/{id}/vital-signs`, `POST /vital-signs/{id}/entered-in-error` | Implausible values are rejected; nothing is flagged normal/abnormal. |
| `GET /diagnoses?q=`, `POST /encounters/{id}/diagnoses`, `PATCH /encounter-diagnoses/{id}` | Catalogue code or free text. The same diagnosis cannot be active twice on an encounter (`409 duplicate_diagnosis`). `PATCH` changes `type`, `status` (active, ruled_out, resolved, entered_in_error) or `is_primary`; entered_in_error needs `reason` and is final; only an active diagnosis can be primary. Nothing is deleted. |
| `GET /encounters/{id}/diagnoses` (`?include_errors=1`), `GET /patients/{id}/diagnoses` (`?active=1`, `?status=`) | The patient history spans encounters and is limited to the caller's facilities; entered-in-error entries are hidden unless asked for. Both are audited. |
| `POST /encounters/{id}/prescriptions`, `GET /prescriptions/{id}`, `POST /prescriptions/{id}/cancel`, `GET /patients/{id}/prescriptions` | `409 allergy_conflict` (with `details.conflicts`) unless `allergy_override_reason` is given. `409 duplicate_therapy` (with `details.duplicates`) when the patient is still on the same medicine under another current prescription, unless `duplicate_override_reason` (15+ characters, stored and audited). The same medicine twice in one request is `422 duplicate_item`. Each prescription gets a number (`RX-000001`) and `valid_until` (`PRESCRIPTION_VALIDITY_DAYS`, default 30). |
| `POST /admissions/{id}/prescriptions` | `prescriptions.write`. The same body, answers and checks as for a visit, for somebody in a bed. It is written on the open visit of the stay; when there is none, one visit of type `inpatient` is opened for the ward, used by every later order, and completed when the stay ends. A prescription that a check stops leaves no visit behind. `409 not_admitted` once the stay has ended. |
| `POST /prescription-items/{id}/stop` | `prescriptions.write`, any prescriber who works at that facility. `reason` (5+ characters, stored encrypted). Ends one medicine while the others go on, also after it was given out. `409 already_stopped`; `409 invalid_transition` for a prescription that was cancelled or rejected. The answer is the prescription. It becomes `cancelled` when every medicine was stopped and nothing was given out, and `completed` when nothing is left to give out. |
| (every prescription in `GET /prescriptions/{id}` and `GET /patients/{id}/prescriptions`) | Also has `prescriber_name`, `rejected_because` (the pharmacist's note), `replaces_number`, `expired`, `repeats_left`, `allowed` (`cancel`, `revise`, `stop`, `repeat`, and `again` for one the pharmacy refused while its visit is open: what the caller may do now), and per item `is_current`, `stopped_at`, `stopped_by_name`, `stop_reason`, `is_controlled`, `unit`, `dispensed`. |
| `POST /prescriptions/{id}/revise` | Prescriber only. Body as for issuing plus `reason`. Cancels the original and issues a linked new prescription in one transaction (`replaces_prescription_id`); refused once dispensing has started. |
| `GET /prescriptions/{id}/document` | The prescription slip as data (number, validity, issuer, prescriber, patient name/MRN/date of birth, items, status). Audited. |
| `POST /encounters/{id}/referrals` | Destination is a facility of the organization (`to_facility_id`) or an outside provider (`to_name`). Numbered `RFL-000001`. `422 self_referral`, `409 duplicate_referral` (same open destination and specialty), `409 encounter_cancelled`. |
| `GET /referrals?direction=outgoing\|incoming&status=`, `GET /patients/{id}/referrals` | Metadata only. Incoming (addressed to the caller's facilities) also shows the patient's name and MRN. |
| `GET /referrals/{id}`, `GET /referrals/{id}/letter` | Reason, outcome and the letter (active diagnoses, no notes or vitals). Visible to the sending facility and the receiving facility only (others get 404). Audited. |
| `PATCH /referrals/{id}` | `status`: `accepted`, `declined` (`reason`), `completed` (`outcome`), `cancelled` (`reason`, sending side only). The receiving facility answers; for an outside provider the sending side records the answer. Closed referrals never change (`422 invalid_transition`). |
| `GET /patients/{id}/care-plans`, `POST /encounters/{id}/care-plans`, `POST /care-plans/{id}/tasks`, `POST /care-plan-tasks/{id}/finish` | Module `nursing`. |
| `POST /encounters/{id}/handovers` | Append-only SBAR summary. |
| `POST /prescription-items/{id}/administrations`, `POST /medication-administrations/{id}/correct`, `GET /patients/{id}/mar` | A correction is a new row (reason always required); the original is marked `superseded`. MAR and care plans are limited to the caller's facilities. |
| `GET /medication-administrations/witnesses?facility_id=` | `nursing.manage`. Who can watch a controlled medicine being given: other active staff with `nursing.manage` at that facility (`membership_id`, `name`). |

**Recording a dose.** `status` (`given`, `refused`, `held`, `missed`), `dose_given`, `reason` (required unless given), `administered_at` (default now), and:
- `entries_seen` (optional): how many entries the medicine had when the person looked. More now: `409 chart_changed`, nothing is saved.
- `witness_membership_id` with `witness_password`: the witness's own password (required with a witness). `422 invalid_witness`; after 5 wrong tries in 5 minutes `429 witness_locked`. Every failure is audited (`medicine.witness_failed`).
- A **controlled** medicine that is given needs a witness or a `reason` (`422 witness_or_reason`).
- `409 medicine_stopped` when the medicine was stopped and `administered_at` is missing or later than that. A dose from before it was stopped can still be recorded.
- `409 prescription_not_active` when the prescription was cancelled or rejected; `409 already_corrected` when an entry was corrected before.

Error codes: `stale_version`, `note_signed`, `not_signed`, `not_author`, `already_signed`, `encounter_closed`, `allergy_conflict`, `prescription_not_active`, `already_corrected`, `patient_inactive`, `duplicate_diagnosis`, `diagnosis_closed`, `reason_required`, `not_active`, `duplicate_therapy`, `duplicate_item`, `duplicate_referral`, `self_referral`, `encounter_cancelled`, `outcome_required`, `not_permitted`, `invalid_transition`; pharmacy: `prescription_expired`.

## Phase 4 endpoints (implemented)

Modules: `patients` + `laboratory` / `radiology`. Orders can be placed from an encounter (facility taken from the encounter) or standalone with `facility_id` + `external_requester`.

### Laboratory

| Endpoint | Notes |
|---|---|
| `GET /lab-tests?q=`, `POST /lab-test-categories`, `POST /lab-tests`, `PATCH /lab-tests/{id}`, `POST /lab-tests/{id}/parameters`, `POST /lab-parameters/{id}/ranges` | Catalogue is per organization and managed with `lab-tests.manage`. Ranges are authored by the laboratory; none are bundled. |
| `GET/POST /lab-requests`, `GET /lab-requests/{id}`, `POST /lab-requests/{id}/cancel`, `GET /lab-requests/{id}/report` | Worklist sorts stat, urgent, routine; filters `status`, `patient_id`, `encounter_id`, `priority`, `overdue=1`, `needs` (what still has to be done: `open`, `collect`, `receive`, `enter`, `verify`) and `q` (the start of a request number or of a tube's accession number). `counts=1` adds `counts` (`open`, `collect`, `receive`, `enter`, `verify`, `overdue`) for the caller's facilities. Each row also has `tests` (names), `needs` and `overdue`. Requests are numbered `LAB-000001`; each test has a `due_at` (order time plus the test's turnaround) and an `overdue` flag. Order by `test_ids` and/or `panel_ids`. `409 duplicate_test` (with `details.duplicates`) when the patient already has the test open (ordered, collected or resulted but not verified) unless `duplicate_override_reason` (15+ characters, stored encrypted and audited); completed and cancelled orders do not count. Non-lab roles see verified results only. Each row of the list carries `patient` (`id`, `mrn`, `name`) for people with `patients.view`, otherwise null. One request (`GET /lab-requests/{id}`) also carries `needs`, `ordered_by_name` and `patient` with `date_of_birth` and `sex`, for checking a tube against the person; each test says which specimen and container it takes. Laboratory staff also get `sent_back_because` and `second_person_needed`, and people with `lab-results.enter` get `parameters` (what to fill in: `unit`, `result_type`, `options`, and `qc_problem` when no result may be reported yet). The report lists verified tests only, with the patient, laboratory, samples, who verified each test and when, and the tests still pending. |
| `POST /lab-requests/{id}/tests` | Add tests or panels to a request that is still open (`409 request_closed` once completed or cancelled; `422 already_on_request`; same duplicate rule). A previously cancelled line is brought back. |
| `POST /lab-request-items/{id}/cancel` | Cancel one test (reason required) while it has no results and is not on a live invoice (`409 cannot_cancel`, `409 already_billed`). Cancelling the last open test cancels the request, or completes it if something was verified. |
| `GET /patients/{id}/lab-results` | Verified results across requests, newest first, current values only (corrections replace). `parameter_id` gives one parameter's series for trending; `from`, `to` bound the entry date. Limited to the caller's facilities; audited. |
| `GET/POST /lab-panels`, `PATCH /lab-panels/{id}` | Order sets authored by the laboratory (`lab-tests.manage`): a named group of tests. Clinicians see active panels. Ordering expands a panel to its tests; later edits do not change existing requests. |
| `POST /lab-requests/{id}/samples`, `POST /lab-samples/{id}/receive | reject`, `GET /lab-samples/{id}/events` | One tube per specimen type; accession `ACC-YYYYMMDD-NNNN`. |
| `POST /lab-request-items/{id}/results`, `POST /lab-request-items/{id}/verify`, `POST /lab-results/{id}/correct` | `409 sample_not_received`, `409 qc_required`, `409 qc_failed`, `403 second_person_required`, `422 incomplete_results`. |
| `GET /critical-results`, `POST /critical-results/{id}/acknowledge` | Acknowledgement note required. Non-lab roles get `pending_verification: true` and no value until the result is verified. Each row carries `patient` as on the worklist. |
| `GET/POST /lab-quality-controls` | Outcome computed from the acceptable range. Rows name the `parameter`, its `unit` and `result_type`, and `performed_by_name`. |

### Radiology

| Endpoint | Notes |
|---|---|
| `GET/POST /imaging-services`, `PATCH /imaging-services/{id}` | Read by whoever asks for or does examinations; changed with `imaging-services.manage`. Services that are not offered are listed only for the latter. |
| `GET /imaging-requests` | `needs`: `open`, `examine`, `finish`, `report`, `sign` or `reported`; `mine=1`; `patient_id`; `encounter_id`; `counts=1` adds how much waits at each step. Most urgent first, then the longest waiting; what is looked up (`mine`, a patient, `reported`) newest first. 50 at a time with `cursor`. Rows name the patient, who asked and who writes the report. |
| `POST /admissions/{id}/imaging-requests` | For somebody in a bed: written on the visit of the stay (ADR-094). |
| `POST /imaging-requests`, `GET /imaging-requests/{id}`, `POST .../schedule | cancel | start-study` | The answer has the examination, files, report and `allowed` (`book`, `start`, `cancel`, `attach`, `finish`, `report`, `change`, `amend`) for the person who asks. A `stat` request is announced to `radiology.manage`. `clinical_indication` required; `422 pregnancy_check_required` for ionising imaging of women aged 12-55 unless `pregnancy_checked=true`. |
| `POST /imaging-studies/{id}/complete`, `POST /imaging-studies/{id}/files`, `GET /imaging-files/{id}` | JPEG/PNG/PDF/DICOM up to 50 MB, content-sniffed, private disk. Ordering clinicians get images only after a final report. `410` when the file is no longer on the server's disk. |
| `DELETE /imaging-files/{id}` | Takes back a file that was attached by mistake, with a `reason`; `409 report_exists` once a report was written from it. Audited. |
| `POST /imaging-studies/{id}/report`, `POST /imaging-reports/{id}/versions | finalise | amend` | Same discipline as clinical notes: `stale_version`, `report_final`, `not_final`, author-only finalisation, amendments with a reason. Whoever asked is told when a report is signed and when it is amended. Radiologists also get all `versions`. |

## Domains and deployment endpoints (implemented, delivery phase 1)

Hospital (tenant context; permissions `deployment.view`, `domains.view`, `domains.manage`; always scoped to the caller's organization, another organization's id is a 404):

| Method and path | Purpose |
|---|---|
| `GET /deployment` | Deployment model, roles, instance and environments, domain count |
| `GET /domains`, `GET /domains/{id}` | Domains with status, certificate state, and DNS instructions while verification is pending |
| `POST /domains` | `{hostname, purpose: staff_portal|patient_portal|appointments|public_profile, facility_id?, certificate_mode?}` |
| `POST /domains/{id}/verify` | Runs the next check now; returns `checks` in plain words |
| `POST /domains/{id}/primary`, `/suspend` (`reason`), `/reinstate`, `/retry`; `DELETE /domains/{id}` | Lifecycle |
| `GET/PUT /organization/branding` | `display_name`, `primary_color` (#rrggbb), `logo_url` (https) |

Public: `GET /host/config` (presentation for the domain the request arrived on; 404 for any host that is not an active customer domain). Edge: `GET /api/internal/domains/allowed?domain=` with `X-Edge-Secret` (200 or 404; 403 wrong secret; 503 no secret configured).

Platform (`platform.domains.view|manage`, `platform.deployments.manage`): `GET /platform/domains`, `POST /platform/domains/{id}/suspend|reinstate`, `GET/POST /platform/deployments`, `PUT /platform/organizations/{id}/deployment` (a dedicated or hospital-owned instance serves one organization only).

Errors use the usual envelope with these codes: `invalid_hostname`, `hostname_reserved`, `hostname_unavailable` (never says who holds it), `already_registered`, `domain_limit`, `facility_invalid`, `invalid_state`, `verification_failed`, `host_not_recognized`, `instance_single_tenant`.

## Integration administration endpoints (implemented, delivery phase 2)

The machine-facing contract is `INTEGRATION_API.md` (`/integration/v1`). These are the people-facing endpoints.

Hospital (permissions `integrations.view`, `integrations.manage`; own organization only, another's id is a 404): `GET /integrations/connections`, `GET /integrations/connections/{id}/events` (metadata only, never payloads), `PUT /integrations/connections/{id}/webhook` (`url` https on a public hostname, optional `event_types`; the signing secret is returned once, with 201), `POST /integrations/connections/{id}/webhook/secret` (rotation), `POST /integrations/connections/{id}/credentials/rotate`, `POST /integrations/connections/{id}/credentials/{keyId}/retire`, `GET /integrations/conflicts`, `POST /integrations/conflicts/{id}/resolve` (`resolution_note`, optional `retry` to resend a dead-lettered event).

Platform (`platform.integrations.manage`): `GET /platform/integrations/connections`, `POST /platform/integrations/connections` (`organization_id`, `transport`, `scopes`, optional mutual-TLS fingerprint; the client secret is returned once), `PUT .../{id}/scopes`, `POST .../{id}/suspend|reinstate|revoke`, `POST .../{id}/public-key`.

Provider review (`platform.marketplace.manage`): `GET /platform/provider-profiles?status=&q=`, `POST /platform/provider-profiles/{id}/review` (`decision`: approve, reject, suspend; `verified`; `note`, required for a rejection).

Extra error codes: `connection_exists`, `invalid_scope`, `rotation_in_progress`, `last_credential`, `unknown_credential`, `https_required`, `invalid_request`, `replay_detected`.
## Phase 5 endpoints (implemented)

Modules: `inventory` (stock and procurement), `pharmacy` + `inventory` + `patients` (pharmacy). The starter plan now includes `inventory`.

### Inventory and procurement

| Endpoint | Notes |
|---|---|
| `GET/POST /inventory-categories`, `GET/POST /inventory-items`, `PATCH /inventory-items/{id}`, `GET/POST /stock-locations`, `GET/POST /suppliers`, `PATCH /suppliers/{id}` | Medications are created through the formulary, not here. |
| `GET /inventory/overview?facility_id=` | `inventory.view`. Every item with what the facility has: `on_hand` (usable), `expired`, `on_order`, `low`, `next_expiry`, `expires_soon` (within `meta.soon_days`), and `places`. Filters `q` (name or start of the code) and `show` (`all`, `low`, `unused`). At most 300 rows; `meta.more` says that there are others. |
| `GET /inventory-items/{id}?facility_id=` | The same figures for one item, with `stock` (each batch in each place) and the last 60 `movements`. Without `facility_id`: wherever the caller works. |
| `GET /stock`, `GET /stock-movements` | Limited to the caller's facilities. Expired stock is not listed as available unless `include_expired=1`. Movements carry the names of the item, batch, place and person, but not whose prescription it was. |
| `GET /inventory/expiring?days=`, `GET /inventory/reorder-alerts?facility_id=`, `GET /inventory/reconcile` | Reorder alerts show on-hand (unexpired) and on-order quantities. Reconcile recomputes every balance from the ledger. |
| `POST /stock-adjustments`, `POST /stock-transfers`, `POST /stock/write-off-expired` | Adjustments need a reason code and note and can never create negative stock (`409 insufficient_stock`). Send `batch_id` for a batch the book knows, or `batch_number` with `expiry_date` for stock that is on the shelf but not in the book (only adds; `422 expiry_required`, `422 batch_expiry_mismatch`). Reason `opening` is for the first count. |
| `GET/POST /purchase-requests`, `GET /purchase-requests/{id}`, `POST /purchase-requests/{id}/decision` | `403 self_approval` when the requester decides. Each carries names, the `order` made from it, `mine` and `allowed` (`decide`, `order`); the single one also what is left of each item (`on_hand`, `reorder_level`). |
| `GET/POST /purchase-orders`, `GET /purchase-orders/{id}` (with its `receipts`), `POST /purchase-orders/{id}/approve | cancel`, `GET/POST /purchase-orders/{id}/receipts` | Receiving needs an approved order; `422 over_receipt`, `422 expiry_required`, `422 batch_expiry_mismatch`, `422 wrong_facility`, `422 location_inactive`. Goods are always valued at the order's unit cost. A purchase order may only reference an approved request of its own facility (`422 request_facility_mismatch`). `allowed`: `approve`, `cancel`, `receive`. Cancelling an order gives its request back (`approved`), so that it can be ordered again. |

### Pharmacy

| Endpoint | Notes |
|---|---|
| `GET/POST /medications`, `PATCH /medications/{id}`, `GET/POST /medication-categories` | Creating a medication creates its stock item. A controlled medicine must require a prescription. |
| `GET/POST /medication-interactions` | Organization-supplied rules only; `source` is mandatory. |
| `GET /pharmacy/prescriptions`, `GET /pharmacy/prescriptions/{id}` | Queue for the caller's pharmacy facilities; the detail view includes screening warnings. |
| `GET /pharmacy/witnesses?location_id=` | `prescriptions.dispense`. Other active pharmacy staff at the location's facility who the server would accept as a witness (`membership_id`, `name` only; a pharmacist cannot read the user list). The queue rows and the prescription detail also carry a `patient` card and `item_count`, and the detail an `item_state` per item (`mapped`, `is_controlled`, `medication`, `dispensed`, `remaining`). |
| `POST /pharmacy/prescriptions/{id}/verify` | `approved`/`rejected`; `mappings` link free-text items to the formulary. `409 override_required` (allergy or contraindicated interaction), `409 acknowledgement_required` (major interaction). |
| `POST /pharmacy/prescriptions/{id}/dispense` | Needs a verified prescription. `409 medicine_stopped` for a medicine the doctor has ended (`item_state[].stopped`). `409 insufficient_stock`, `422 over_dispense`, `422 witness_required` / `invalid_witness` (controlled medicines need `items[].witness_membership_id` AND `items[].witness_password`), `429 witness_locked`, `409 allergy_conflict`, `422 medication_inactive`. All-or-nothing. |
| `POST /pharmacy/sales`, `GET /pharmacy/dispensations` | Over-the-counter: `422 prescription_required` for prescription-only or controlled items, `422 no_price` for an unpriced medicine. `payment_method` (`cash`, `card_pos`, `bank_transfer`) is required, with `payment_reference` for anything but cash. The sale gets a number (`SALE-000001`) and records the counter tender (`paid_minor` = the total). Totals are derived from the price snapshot on each dispensed line. |
| `GET /pharmacy/sales` | Sales history, newest first. Filters: `from`, `to`, `patient_id`, `facility_id`, `status=active\|voided`, `number`, `mine=1`. Limited to the caller's facilities. |
| `GET /pharmacy/sales/{id}`, `GET /pharmacy/sales/{id}/receipt` | The sale with lines (one per medicine) and void details; the receipt as data (seller, customer if any, items, total, payment, status). Receipt views are audited. |
| `POST /pharmacy/sales/{id}/void` | Body: `reason`, `disposition` (`restock` puts every unit back in its batch as a `sale_return` movement; `write_off` keeps the stock out), and `refund_method` (+ `refund_reference` for non-cash) when money was taken. Once only (`409 already_voided`, also a unique index); within `PHARMACY_OTC_VOID_WINDOW_HOURS` (default 24, `409 void_window_passed`); refused when the sale is on a live invoice (`409 already_billed`); optional `PHARMACY_VOID_REQUIRES_OTHER_PERSON` (`403 other_person_required`). `422 batch_expired` when a batch expired since the sale (write it off instead). Audited. |
| `GET /pharmacy/sales/summary` | One day's till (`date`, default today; `facility_id`): sales count, voids, gross, refunded, net, takings by payment method. Sales made before payments were recorded are counted in `sales_without_payment_record`, not guessed at. |

Prescriptions now accept `items[].medication_id` and `dispensing_facility_id`; statuses are `issued`, `verified`, `rejected`, `completed`, `cancelled`.

## Phase 6 endpoints (implemented)

Modules: `finance` + `patients` (billing, payments, ledger); `insurance` as well for insurers, policies and claims (not in the starter plan). All amounts are integer minor units (kobo). Everything is limited to the caller's facilities; other facilities' records answer `404`.

### Billing and payments

| Endpoint | Permission | Notes |
|---|---|---|
| `GET/POST /billable-services`, `PATCH /billable-services/{id}` | `billing.view` / `billing.manage` | Catalogue for consultations, procedures, beds. |
| `GET/POST /invoices`, `GET /invoices/{id}` | `billing.view` / `billing.manage` | Detail includes items, payments, claims, `balance_minor`, `payment_status` and the patient's name and MRN (billing staff need to know who is paying). |
| `POST /invoices/{id}/items` | `billing.manage` | `type`: `service`, `manual`, or a price snapshot from another module: `lab_request_item`, `imaging_request`, `dispensation_item` (must be the same patient and facility, not cancelled, priced). `409 already_billed`, `422 no_price`, `422 line_total_zero`, `422 line_too_large`. |
| `DELETE /invoices/{id}/items/{itemId}`, `PUT /invoices/{id}/discount` | `billing.manage` | Draft only. A discount needs a reason (10+ chars); above `finance.discount_approval_percent` (10%) it needs `refunds.approve`. Changing the lines clears the discount. |
| `POST /invoices/{id}/issue`, `POST /invoices/{id}/void` | `billing.manage` | Issuing numbers the invoice and posts to the ledger. Void posts a reversing entry; refused with payments (`409 invoice_has_payments`), claims, or a pending/parked online payment. |
| `POST /invoices/{id}/payments` | `payments.take` | Requires an `Idempotency-Key` header. A retry returns the original receipt (`200`, `replayed: true`); the same key with different details is `409 idempotency_conflict`. `422 overpayment`. |
| `POST /invoices/{id}/payment-intents`, `GET /invoices/{id}/payment-intents` | `payments.take` / `billing.view` | `404 gateway_not_configured` unless `FINANCE_GATEWAY` is set. |
| `POST /payment-intents/{id}/cancel` | `payments.take` | Abandon a pending checkout. |
| `POST /payment-intents/{id}/resolve` | `refunds.approve` | For a callback that could not be applied (`needs_review`): `apply` (records it if it still fits) or `dismiss` (money returned outside the system); a note is required. |
| `POST /webhooks/payments/{gateway}` | none (signature) | Unauthenticated by design. `401 invalid_signature`, `503 gateway_not_configured`. Outcomes: `paid`, `duplicate`, `failed`, `needs_review`, `ignored`. |
| `GET /payments`, `POST /payments/{id}/refunds` | `billing.view` / `payments.take` | A refund is a request until someone else approves it. |
| `GET /refunds`, `POST /refunds/{id}/decision` | `billing.view` or `refunds.approve` | `403 self_approval` when the requester decides. Approval posts to the ledger; the money itself is returned outside this system. |

### Finance reports (`finance.reports`)

`GET /finance/trial-balance?from&to`, `GET /finance/receivables-aging`, `GET /finance/collections?from&to`, `GET /finance/reconcile`. Reports are limited to the caller's facilities; reconcile needs organization-wide access and proves that the ledger agrees with the invoice and claim balances, that every entry balances, and lists gateway payments nobody has applied yet.

### Insurance (`insurance.manage`; `billing.view` can read insurers and claims)

| Endpoint | Notes |
|---|---|
| `GET/POST /insurers`, `PATCH /insurers/{id}` | `hmo`, `insurer`, `corporate`, `government`. |
| `GET /patient-policies?patient_id`, `POST /patient-policies`, `GET/PATCH /patient-policies/{id}` | Member numbers are encrypted; lists show them masked, the single view shows them in full and is audited. `422 duplicate_policy`. |
| `GET/POST /claims`, `GET /claims/{id}` | `422 exceeds_cover` (policy coverage % of the invoice, counting open claims), `422 exceeds_balance`, `422 policy_not_valid`, `422 policy_patient_mismatch`, `422 insurer_inactive`. |
| `POST /claims/{id}/submit`, `/adjudicate`, `/settlements`, `/close`, `/cancel` | Staff record what the payer told them; nothing is sent to any insurer. Adjudicate needs a reason for any unapproved part. A repeated remittance reference is `409 duplicate_settlement`. `close` hands an unpaid approved remainder back to the patient. |
| `POST /claims/{id}/resubmit` | A **rejected** claim (approved zero) only: creates a new draft claim that points back at it (`resubmission_of`), default amount the rejected one, `note` (10+ characters, what was corrected) required. Once per rejected claim (`409 already_resubmitted`, backed by a unique index), at most `INSURANCE_MAX_RESUBMISSIONS` (default 2) down a chain (`409 resubmission_limit`); the new claim obeys every rule of a first claim and carries the pre-authorization. |
| `GET /claims/{id}/form` | The claim as the insurer needs it: provider, insurer, member (**full** member number, name, date of birth, MRN), invoice lines, claimed amount, authorization, resubmission link. Audited. Diagnosis codes appear only for a reader who also holds `diagnoses.view` (otherwise `diagnoses_withheld`). |
| `GET /claims/aging` | What insurers still owe by insurer and age since submission (0-30, 31-60, 61-90, over 90 days; `as_of` defaults to today). Submitted claims count at the amount claimed, approved ones at approved minus paid. `insurance.manage` or `billing.view`. |
| `GET/POST /pre-authorizations`, `GET /pre-authorizations/{id}` | Record a request for the insurer's agreement before a service (`patient_id`, `policy_id`, `facility_id`, `description` (encrypted), `estimated_minor`); numbered `PA-000001`. Nothing is sent to the insurer. |
| `POST /pre-authorizations/{id}/decision` | `outcome` `approved` (needs `authorization_code`, `approved_minor`, `valid_until`) or `declined` (needs `note`). Once (`409 preauth_not_pending`). An approval past its date reads as `effective_status: expired`. |
| `POST /pre-authorizations/{id}/cancel` | Only while still waiting for the insurer. |

Claim creation also takes `pre_authorization_id`: it must be approved, current, for the same policy and patient, and the claims drawn on it cannot exceed it (`422 preauth_not_usable`, `preauth_policy_mismatch`, `exceeds_preauth`; cancelled and rejected claims give their share back). An insurer with `requires_preauth` refuses a claim without one (`422 preauth_required`). An insurer with `filing_days` refuses a claim, at creation and again at submission, once that many days have passed since the invoice was issued (`422 filing_deadline_passed`). Both settings are on `POST/PATCH /insurers`.

## Phase 7 endpoints (implemented)

Modules: `admissions` (+ `patients`), `emergency` (+ `patients`), `theatre` (+ `patients`), `hr`. The Professional plan now includes all four. Everything is limited to the caller's facilities (`404` otherwise). Clinical free text (admission reason and discharge summary, ED complaint and triage findings, surgical notes) is returned only to users holding `encounters.manage`; administrators and bed managers see `null`.

### Wards, beds, admissions

| Endpoint | Permission | Notes |
|---|---|---|
| `GET/POST /wards`, `PATCH /wards/{id}`, `POST /wards/{id}/beds`, `GET /beds` | structure: `facilities.manage`; read: `admissions.manage`, `encounters.manage` or `nursing.manage` | |
| `GET /wards/{id}` | read permissions above | One ward with every bed: `label`, `status`, `status_note`, `updated_at`, and the `admission` in it. The reason for admission and the discharge summary are left out, because this is a list that stays open on a desk. |
| `POST /beds/{id}/status` | `admissions.manage` | Housekeeping only: cleaning -> available, available/cleaning <-> out_of_service (note required). An occupied bed changes only by transfer or discharge (`409 invalid_bed_transition`). |
| `GET /admissions`, `GET /admissions/{id}`, `GET /admissions/occupancy` | read permissions above | Viewing an admission is audited; the detail includes `bed_history` (bed, ward, who, when), `admitted_by_name` and `discharged_by_name`. Every admission carries `ward_name`, `bed_label`, `attending_name` and `patient` (`id`, `mrn`, `name`, `date_of_birth`, `sex`); `patient` is `null` for someone without `patients.view`. |
| `GET /admissions/attending?facility_id=` | `admissions.manage` | Who can be the responsible doctor: active staff who may sign clinical notes and work at that facility (`membership_id`, `name`, `is_you`). |
| `POST /admissions` | `admissions.manage` | `409 bed_unavailable`, `409 already_admitted`, `422 ward_inactive`, `422 invalid_staff`. Emergency admissions are made by closing the ED visit. |
| `POST /admissions/{id}/transfer`, `POST /admissions/{id}/discharge` | `admissions.manage` | Discharge types: `discharged`, `referred`, `lama`, `absconded`, `deceased`. The vacated bed goes to `cleaning`. |
| `GET /admissions/{id}/bed-days`, `POST /admissions/{id}/bed-days/accrue`, `POST /admissions/{id}/bed-days/bill` | `admissions.manage`; bill: `billing.manage` | **Bed-day charges.** A ward carries `daily_rate_minor` (set on create/update ward). A stay is charged per calendar day present: the admission day counts, the discharge day does not, minimum one day. One row per day at the rate of the ward the patient was in when it was accrued (accrual runs on transfer, on discharge, daily by `admissions:accrue-bed-days`, and before billing), so later rate or ward changes never alter a charged day; unpriced days are recorded at 0 and never back-charged. `bill` puts the unbilled days on a draft invoice of the same patient and facility, one line per ward and rate (`409 nothing_to_bill`, `404 source_not_found`); days become billable again if the line is removed or the invoice voided. |
| `POST /wards/{id}/rounds`, `GET /wards/{id}/rounds`, `GET /ward-rounds/{id}`, `POST /ward-rounds/{id}/entries`, `POST /ward-rounds/{id}/end` | `encounters.manage` | **Ward rounds.** One open round per ward (`409 round_open`, unique index); one entry per admitted patient per round (`already_seen`, `not_on_ward`); ending reports who on the ward was not seen. Notes and plans are encrypted clinical text. |
| `GET /admissions/{id}/round-entries` | `encounters.manage` | What the rounds of this stay found, newest first. |
| `GET /wards/{id}/medicines`, `GET /admissions/{id}/medicines` | `clinical-notes.view` and `prescriptions.view` | **Medicines on the ward.** Per patient in a bed: `allergies` (`null` for someone who may not read them) and `medicines`, each with `state` (`current`, `stopped`), `stopped_because`, `stopped_at` and `stopped_by` (when a doctor ended that one medicine), `is_controlled`, `entries_count`, `last` and `last_given`. The second also has `entries` (all of them, with `superseded`) and `before` (ordered before the stay). A medicine belongs to a stay when it was ordered in its visit, or for this patient at this facility while the stay lasted. Both are audited. |
| `GET /wards/{id}/handover-draft`, `POST/GET /wards/{id}/handovers`, `GET /ward-handovers/{id}`, `POST /ward-handovers/{id}/acknowledge` | `nursing.manage` (module `nursing`) | **Ward handover** at shift change: ward summary plus an SBAR entry per admitted patient with a risk flag. The reply lists admitted patients left out (`patients_without_item`). Acknowledged once by someone other than the author. |

**Names and beds.** Rounds and handovers carry `ward_name`, who started, ended, wrote or received them (`…_name`), and per patient `bed` and `patient`. An open round lists `not_seen` with the `last_entry` of each patient. A handover says whether it `is_yours`. The draft carries `last_item` per patient and `last_handover_id`; sent back with the handover, a second one written at the same time is refused (`409 handover_exists`).
| `POST/GET /surgical-cases/{id}/anaesthesia`, `POST /anaesthesia-records/{id}/events`, `POST /anaesthesia-records/{id}/finalize` | `theatre.manage` + `encounters.manage` | **Anaesthesia record**: technique, ASA class, then an append-only timeline of drugs, fluids, vitals and events (from the sign-in on, `409` before it). Finalizing locks it. Names of the people who wrote come with it. |
| `POST/GET /surgical-cases/{id}/recovery`, `POST /recovery-records/{id}/observations`, `POST /recovery-records/{id}/discharge` | same | **Recovery stage** after a completed case: Aldrete observations; leaving needs the latest score to reach `THEATRE_RECOVERY_MIN_SCORE` (default 9) or an `override_reason` (`409` otherwise). |
| `POST/GET /surgical-cases/{id}/implants`, `POST /implants/{id}/removal`, `GET /implants?serial=&lot=` | same | **Implants**: a serial or lot number is required (`identifier_required`), expired devices refused. The search finds the patients with a device for a recall; audited. |
| `POST/GET /surgical-cases/{id}/supplies` | `theatre.manage` (module `inventory`) | Consumables issued from a stock location at the case's facility, first expiry first out; one row per batch so a recalled batch leads to its cases. |
| `POST /emergency/visits/{id}/resuscitation`, `GET /emergency/visits/{id}/resuscitations`, `POST /emergency/resuscitations/{id}/events`, `POST /emergency/resuscitations/{id}/end` | `emergency.manage` + `encounters.manage` | **Resuscitation record**: timed, append-only events; one running at a time per visit. Ending as `deceased` does not record the death: a doctor closes the visit as deceased. |

Closing an ED visit as `deceased` now always needs a doctor and `died_at`. For an **unidentified** patient the time and cause are kept on the visit and the death is recorded automatically when the patient is identified (`POST /emergency/visits/{id}/identify`).

### Notifications, messages, reports
| Endpoint | Permission | Notes |
|---|---|---|
| `GET /notifications` (`?unread=1`), `GET /notifications/unread-count`, `POST /notifications/{id}/read`, `POST /notifications/read-all` | the signed-in user | In-app notifications. Raised for: a referral sent to your facility (to staff with `referrals.manage` there), an answer to a referral you made, a critical lab result you ordered, a staff message. Text is generic; it never carries clinical values. |
| `GET /messages/outbox`, `POST /messages/outbox/{id}/retry`, `POST /messages/outbox/{id}/cancel` | `messaging.manage` | The email/SMS outbox (status, attempts, errors; never the address or text). A message is queued in the same transaction as its cause, delivered by `messages:dispatch` (every minute), retried with growing delay up to `MESSAGING_MAX_ATTEMPTS` (5). Patient messages go to the patient's own contact; marketing needs a granted `marketing` consent; next-of-kin only when explicitly chosen; gaps are recorded as `skipped` with the reason; a duplicate `dedupe_key` is not queued twice. |
| `GET/POST /staff-messages`, `GET /staff-messages/sent`, `GET /staff-messages/{id}` | any staff member | Direct messages between active staff of the organization, in threads; encrypted; only sender and recipient can read. Not part of the clinical record. |
| `GET /reports/operations`, `/reports/clinical` | `reports.view` | `from`, `to` (default last 30 days, at most a year), `facility_id`, `format=csv`. Counts, durations and money by the caller's facilities. No patient or clinical text appears. Days are the organization's own (its `timezone`). `previous` has the main numbers for the same number of days before, `over_time` the same numbers by day (up to 62 days), by week from Monday (up to 183) or by month, each step with `from` and `to`. `to` before `from` is 422. The CSV is a table for people: section, item, figure, value; money in naira. Every read is audited. |
| `GET /reports/finance` | `finance.reports` | Invoiced, revenue by category, collected by method, refunds, claims by status, counter sales. Same parameters, `previous` and `over_time`. |
| `POST /patients/{id}/death`, `GET /patients/{id}/death`, `POST /patients/{id}/death/reverse` | `clinical-notes.sign` (doctors) to record; `patients.view` to read (the cause of death only with `clinical-notes.view`); `patients.reverse_death` to reverse | Record a death: `facility_id`, `died_at` (not in the future, not before birth), `place` (`ward`, `ed`, `clinic`, `home`, `in_transit`, `other`), optional `cause_of_death` (encrypted). The patient becomes `deceased` (`deceased_at` set), which stops new encounters, admissions and orders for them, and the same step closes what was open: the admission is discharged (bed to cleaning), open encounters and emergency visits are closed, future appointments and waiting-list entries are cancelled, prescriptions not yet dispensed are cancelled (`effects` in the response counts them). Lab and imaging already in progress finish; billing is untouched. `409 already_deceased`. Reversal needs a reason (10+ characters) and is audited; it restores the patient but does **not** bring back what the death cancelled. One standing record per patient (unique index); a reversed record is kept. |

**Discharging an admission as `deceased`, closing an emergency visit as `deceased` (patient identified) and completing an encounter with disposition `deceased` now require `died_at`, only a doctor (`clinical-notes.sign`) may do them, and they record the death in the same transaction (a failure rolls the whole step back).** `cause_of_death` is optional on all three. A death in the ED for an unidentified patient closes the visit only: record the death once the patient is identified.

### Emergency

| Endpoint | Notes |
|---|---|
| `GET /emergency/board` | Open visits: untriaged first, then red to blue, then longest waiting. `state=closed`: who left in the last 24 hours. `state=all` with `patient_id`: every visit of one patient. Also `facility_id`. A row has the patient (with date of birth and sex), `clinician_name`, `mine` and the `resuscitation` that is under way. |
| `GET /emergency/visits/{id}` | As a row, with `assessments` (who and when), `registered_by_name`, `encounter_id`, `admission_id`, the number of `resuscitations`, and `allowed`: what the caller may do next (`triage`, `treat`, `identify`, `record`, `resuscitate`, `leave`, `discharge`, `transfer`, `admit`, `die`). |
| `GET /emergency/clinicians?facility_id=` | The doctors who can see a patient there. |
| `POST /emergency/visits/{id}/record` | Also needs `encounters.manage`. Opens the visit (`encounter_id`) that notes, vital signs and orders are written on, or returns the one that is open. `409 identity_required` while the patient is unknown, `409 visit_closed`. It ends with the emergency visit; `POST /encounters/{id}/complete` and `/cancel` answer `409 in_emergency` until then. |
| `POST /emergency/visits` | Patient or a short description (`temp_label`) when unidentified; `422 identity_required`. `409 already_here` with `details.visit_id` when the patient has an open visit at that facility; `POST .../identify` answers the same. |
| `POST /emergency/visits/{id}/triage` | Any number of (re)assessments; all are kept. Categories: red, orange, yellow, green, blue. Red sends the notice `emergency_red` to the doctors of the facility, once, unless one is with the patient. |
| `POST .../start-treatment`, `.../identify`, `.../close` | `409 triage_required`; `close` outcomes: `admitted` (needs `bed_id`, an identified patient and `admissions.manage`; the admission and the close are one transaction), `discharged`, `transferred`, `lwbs` (never after treatment started), `deceased`. `409 resuscitation_running` while one is under way. |

### Theatre

`GET/POST /theatres`, `PATCH /theatres/{id}`, `GET/POST /surgical-cases`, `GET/PATCH /surgical-cases/{id}`, `POST /surgical-cases/{id}/consent | start | complete | cancel`, `POST /surgical-cases/{id}/checklist/{sign_in|time_out|sign_out}`. Scheduling refuses overlaps for the theatre, the surgeon and the anaesthetist (`409 schedule_conflict`); surgery cannot start without consent, a complete sign-in and time-out (`409 checklist_required`) and cannot be completed without the sign-out. Checklist phases are recorded once, in order, and every item must be confirmed.

| Method and path | Permission | What it does |
|---|---|---|
| `GET /theatre/board?date=&facility_id=` | `theatre.manage` | One day: `operations`, `earlier` (what an earlier day left open; only for today), and `days` with the number of operations of that week. Days are the hospital's own; without `date` it is today. |
| `GET /theatre/staff?facility_id=` | `theatre.manage` | Who can be planned at a facility, doctors first. Names only. |
| `GET /theatre/stock?facility_id=&q=` | `theatre.manage` (module `inventory`) | What can be taken for an operation: no medicines, nothing expired. |
| `PATCH /surgical-cases/{id}` | `theatre.manage` | Another time, room or team. Until the sign-in (`409 checklist_started`). Operation, side and patient cannot be changed. The same clashes are refused as for a new one. |
| `GET /theatres`, `POST /theatres`, `PATCH /theatres/{id}` | `facilities.manage` (the list also `theatre.manage`) | The rooms: `name`, `is_active`. What is planned in a closed room stays. |

A case carries the names of the room and the team, `step` (what comes next: `consent`, `sign_in`, `time_out`, `start`, `sign_out`, `complete`, `finished`, `in_recovery`, `left_recovery`, `cancelled`), and, when one is read by itself, the checklists, `next_checklist` with its items, and `allowed`: what this person may do now. `GET /surgical-cases?patient_id=` lists the operations of a patient, newest first. The team is told by a notice of the kind `operation`. Recording a death cancels the patient's planned operations (`operations_cancelled` in the answer).

### Human resources

| Endpoint | Permission | Notes |
|---|---|---|
| `GET /hr/staff?licence_expiring_within_days=`, `GET /hr/staff/{membershipId}`, `PUT /hr/staff/{membershipId}/profile` | `hr.manage` | Everybody who works here, also people without a record yet (`has_profile`), with `licence_expired`, `licence_ends_soon` (60 days), `here_since`, `on_leave_until` and `next_shift`. Licence numbers are encrypted and only in the answer about one person. HR sees only staff who work at their facilities. |
| `GET /hr/today?facility_id=` | `hr.manage` | The hospital's own day: `planned` shifts with `in_at`/`out_at`, `also_here` (clocked in without a shift), `on_leave` (until when, not which kind). |
| `GET /hr/shifts?facility_id=&membership_id=&from=&to=&status=`, `POST /hr/shifts`, `POST /hr/shifts/{id}/cancel` | `hr.manage` | With names, and `on_leave` when leave was approved after the shift was planned. At most 3000 rows; `more` says that there are others. `409 shift_overlap`, `409 on_leave`. The person gets a notice (`shift`). |
| `POST /hr/shifts/plan` | `hr.manage` | Several shifts of one person: `times[{starts_at, ends_at}]`. Answers `planned` (how many) and `refused[{starts_at, code, message}]`; `201` when at least one was planned, otherwise `200`. One notice for all of them. |
| `GET /hr/leave-requests?status=&membership_id=&from=`, `POST /hr/leave-requests/{id}/decision` | `hr.manage` | Each with `working_days`, `clashing_shifts`, `allowance` (while it waits) and `mine`. `403 self_approval`; the response says how many planned shifts now clash. |
| `GET /hr/attendance` | `hr.manage` | |
| `GET /my/shifts`, `GET/POST /my/leave`, `POST /my/leave/{id}/cancel`, `GET/POST /my/attendance` | any staff member | Self-service. `GET /my/attendance` says since when somebody is clocked in, and their last two weeks. Clocking in and out must alternate (`409`). A request for leave tells the staff office (`leave_request`), the decision tells the person (`leave_decided`); neither notice names the kind of leave. |

## Phase 8 endpoints (implemented)

Full description in MARKETPLACE_ARCHITECTURE.md. Module `marketplace` (included in the Professional plan).

| Endpoint | Auth | Notes |
|---|---|---|
| `GET /public/meta`, `GET /public/facilities`, `GET /public/facilities/{slug}` | none | Published listings only, allow-listed fields. `422` for a state outside Nigeria. Filters on the list: `q` (name, town, state or service), `state`, `city`, `type`, `service_category`, `insurer`, `emergency`, `verified`, `bookable`. Each row also has `opening_hours`, up to four `service_names`, `service_count` and `consultation_from_minor` (the lowest listed consultation price, or null). |
| `GET /public/doctors` | none | Filters `q`, `specialty`, `state`, `city`, `verified`. Rows are `{doctor, facility}`; `meta.specialties` lists what can be chosen. Only doctors who agreed to be listed, at published listings. |
| `GET /public/insurers` | none | The insurer names that visible listings say they accept. |
| `GET /public/suggest?q=` | none | From 2 characters, optional `state`. Up to four each of facilities, doctors, specialties, services, medicines and locations. Own limit: 120 a minute per address. |
| `POST /public/facilities/{slug}/booking-requests` | none | Body: `name`, `phone` (Nigerian mobile), `preferred_date` (today to +60 days), `preferred_window`, optional `provider_id`, `service_id`, `note` (300 chars), `consent: true`. `201` with a reference; `422 invalid_phone`; `429 too_many_requests` (3 per number per facility per day). |
| `POST /public/booking-requests/lookup` | none | `reference` + `phone`; a wrong pair is `404`, same as an unknown reference. |
| `GET/PUT /facilities/{id}/marketplace-profile` | `marketplace.manage` | PUT creates or edits; the slug is fixed at creation. |
| `POST /marketplace-profiles/{id}/submit`, `/unpublish` | `marketplace.manage` | `422 profile_incomplete` lists what is missing. |
| `POST /marketplace-profiles/{id}/services`, `PATCH .../services/{sid}`, `POST .../providers`, `PATCH .../providers/{pid}` | `marketplace.manage` | A doctor needs `consent_recorded: true`. |
| `GET /marketplace/booking-requests`, `POST /marketplace/booking-requests/{id}/decision` | `marketplace.manage` | Limited to the caller's facilities. Confirming needs `confirmed_for`. |
| `GET /platform/marketplace/profiles?status=`, `POST /platform/marketplace/profiles/{id}/review` | `platform.marketplace.manage` | `action`: `approve` (optional `verified`), `reject`, `suspend` (note required), `reinstate`. |

## Phase 9 endpoints (implemented)

| Endpoint | Auth | Notes |
|---|---|---|
| `GET /public/medicines?q=` | none | `q` required (2+ characters); filters `state`, `city`, `in_stock`. Each row: medicine, `requires_prescription`, `availability` (`in_stock`/`low`/`out`), `as_of`, and the pharmacy's slug, name, city, state, phone. Never quantities or prices. |
| `GET /public/services?q=&category=` | none | Needs a term or a category; also `max_price_minor` and `sort` (`name` or `price`). Each row: the service (with `prep_instructions`, `turnaround_hours`, "from" price) and the facility card. |
| `GET/POST /marketplace-profiles/{id}/medicines`, `DELETE .../medicines/{mid}` | `marketplace.manage` | `422` for controlled medicines, duplicates, or medicines of another organization. |

## Phase 10 endpoints (implemented, server side only)

Module `sync` (Professional plan and above). Full description in OFFLINE_SYNCHRONIZATION.md.

| Endpoint | Token | Notes |
|---|---|---|
| `POST /sync/devices`, `GET /sync/my-devices`, `POST /sync/devices/{id}/token` | login | Request a device for facilities you work at; collect its `sync`-only token once approved (shown once). |
| `GET /sync/devices`, `POST /sync/devices/{id}/approve` | login, `sync.devices.manage` | `403 self_approval`. |
| `POST /sync/devices/{id}/revoke` | login (owner or `sync.devices.manage`) | Deletes the device token at once. Reason required. |
| `GET /sync/conflicts`, `POST /sync/conflicts/{id}/resolve` | login, `sync.conflicts.resolve` | Reason and payloads are encrypted at rest. |
| `GET /sync/snapshot`, `GET /sync/changes?cursor=` | device (`sync` ability); feed item types: `patient`, `encounter`, `appointment`, `queue_entry`, `queue` (queues of the device's facilities; in the snapshot they come with the first page only), `vital_sign` | `409 full_resync_required`, `403 no_facilities`, `403 device_revoked` (wipe). |
| `POST /sync/mutations` | device | `device_time` plus up to 50 `{client_mutation_id (uuid), type, payload}`; types `vital.record`, `patient.register`, `appointment.check_in`. Per-mutation `applied` / `duplicate` / `conflict` / `rejected`. `409 clock_skew`. |
| `GET /sync/my-conflicts` | device | |

## Refund payouts and receipts

| Method and path | Who | What |
|---|---|---|
| `POST /refunds/{id}/payout` | `payments.take` | Body `{method: cash|card_pos|bank_transfer|provider_dashboard, reference?}` (reference required unless cash). Approved refunds only, once only (`payout_recorded` 409, `refund_not_approved` 409). No ledger effect. |
| `GET /refunds?payout=pending|paid` | `billing.view` or `refunds.approve` | Filter by payout state. Rows now carry `refund_number`, `payout_status`, `payout_method`, `payout_reference`, `paid_out_at`. |
| `GET /payments/{id}/receipt` | `billing.view` | Receipt data for one payment, including approved refunds against it. |
| `GET /refunds/{id}/receipt` | `billing.view` | Receipt data for an approved refund, with its payout. |

## Packages and entitlements (delivery phase 7)

| Method and path | Who | What |
|---|---|---|
| `GET /organization/entitlements` | `subscriptions.view` | The package, each allowance (`max_domains` null = unlimited, `deployment_models`, `webhooks`, `advanced_auth`, `branding`), which keys are overridden, and usage (`domains`). |
| `POST /platform/organizations/{id}/demo/extend` | `platform.organizations.manage` | Gives a demo organization (one with `demo_expires_at`) a fresh `salora.demo.lifetime_hours` (default 72) and reactivates it if it was suspended. 422 `not_a_demo` for any other organization. `PATCH /platform/organizations/{id}/status` to `verified` on an expired demo is 422 `demo_expired`. Audited. |
| `POST /platform/demo/load` | `platform.organizations.manage` | Creates the demo hospital if there is none, adds what is missing and a new day of work, and gives it a fresh 72 hours. Body: `new_password` (optional, boolean): a new password for every demo account, and everyone is signed out of the demo. Answer: `organization`, `created`, `added` (counts), `not_loaded` (`part`, `reason`), `accounts` (`role`, `email`) and `password`, which is null unless this call set it. The same day again adds only what has run out, such as appointments still to come. 409 `already_loading`, 409 `demo_not_recognised` (the demo accounts exist but their hospital has no demo mark), 409 `demo_closed`, 422 `demo_not_created` (production never creates one here). Audited as `platform.organization.demo_loaded` on the platform's trail and the demo hospital's. The days before today (`DEMO_HISTORY_DAYS`, 56) are filled as well; after `DEMO_HISTORY_SECONDS` (75) the rest of them is left for the next call and named in `not_loaded`. The first call can take two minutes. |
| `PUT /platform/organizations/{id}/entitlements` | `platform.subscriptions.manage` | Body `{overrides: {...}, reason}`. Replaces the organization's overrides; `{}` clears them. Unknown keys and wrong types are 422. Audited. |
| `GET /platform/plans` | `platform.organizations.view` | Plans now include `entitlements`. |

Refusals: `package_limit` (403, a count is used up) and `not_in_package` (403 on the main API, 422 when assigning a deployment instance; 403 with the integration error envelope on `/integration/v1`-backed actions).

## Later additions (clinical, laboratory, finance, pharmacy, HR)

| Endpoint | Permission | Notes |
|---|---|---|
| `POST /death-records/{id}/certificate`, `GET /death-records/{id}/certificates`, `GET /death-certificates/{id}/document`, `POST /death-certificates/{id}/void` | `clinical-notes.sign` to issue and void; read: `clinical-notes.view` or `mortuary.manage` | The doctor's certificate of cause of death as data (immediate, antecedent, underlying cause with an ICD-10 code checked against the catalogue, manner). One standing certificate per death (`409 certificate_exists`); a correction voids it and issues another. Any manner but `natural` sets `coroner_referral_required`. It is the hospital's record, **not a civil registration**. |
| `POST /death-records/{id}/mortuary`, `GET /mortuary-cases`, `GET /mortuary-cases/{id}`, `POST /mortuary-cases/{id}/move`, `/hold`, `/hold/lift`, `/release` | `mortuary.manage` (doctors, nurses, administrators) | Chain of custody for the body (append-only events). Release needs a standing certificate, no hold, and the collector's name, relationship and identity document (encrypted); a death not certified natural needs a coroner hold placed and lifted with a reference first. The workflow never looks at the bill: a body is not held for payment. |
| `POST /death-records/{id}/notify-next-of-kin` | `clinical-notes.sign` or `mortuary.manage` | Queues an SMS/email to each next-of-kin contact asking them to contact the hospital. It does not say the patient has died. Once per contact per death. |
| `POST /encounters/{id}/fluid-entries`, `GET /encounters/{id}/fluid-balance`, `GET /patients/{id}/fluid-balance`, `POST /fluid-entries/{id}/entered-in-error` | `nursing.manage` | Intake and output charting; totals over the last N hours; wrong entries drop out of totals but are kept. |
| `POST /encounters/{id}/nursing-assessments`, `GET /patients/{id}/nursing-assessments`, `POST /nursing-assessments/{id}/entered-in-error` | `nursing.manage` | Braden, Morse, GCS and pain scored from the individual answers (every answer required and within the tool's values). The bands are the published ones and describe a score; they do not decide care. |
| `GET/POST /hr/public-holidays`, `PUT /hr/staff/{id}/leave-entitlements`, `GET /hr/staff/{id}/leave-balance`, `GET /my/leave/balance` | `hr.manage` | Leave is counted in working days (Monday to Friday less the hospital's holidays; none are shipped). A leave type with a yearly allowance cannot be over-requested (`409 insufficient_balance`), counting pending and approved leave, year by year; a type with no allowance row is not capped. |
| `GET/POST /hr/training-courses`, `POST /hr/staff/{id}/training`, `GET /hr/staff/{id}/training`, `GET /hr/training/compliance`, `GET /my/training` | `hr.manage` | Courses with optional validity; completion sets the expiry; compliance lists staff missing, expired or soon-to-expire on mandatory courses. A certificate is `current`, `expiring` (within 60 days) or `expired`. |
| `POST /hr/staff/{id}/appraisals`, `PATCH /hr/appraisals/{id}`, `POST /hr/appraisals/{id}/submit`, `GET /hr/appraisals`, `GET /my/appraisals`, `POST /my/appraisals/{id}/acknowledge` | `hr.manage`; own: any staff | Draft, submit, acknowledge by the person. Only HR and the person appraised (once submitted) can read it. Nobody appraises themselves. |
| `POST /prescriptions/{id}/repeat` | `prescriptions.write` or `pharmacy.manage` | The next supply of a prescription issued with `repeats_allowed` (0-11) and `repeat_interval_days`: needs the previous one fully dispensed and the interval since its last supply; becomes a new prescription the pharmacy verifies and dispenses, without the medicines that were stopped (`409 all_stopped`); screened again; never for a controlled medicine; once per prescription (unique index). |
| (prescribing rules) | | **Controlled** formulary medicines need a written quantity, days (at most `PRESCRIBING_CONTROLLED_MAX_DAYS`, default 30) and no repeats (`422 controlled_rules`). **Drug class**: an allergy matching the medicine's category stops it like an ingredient match. **Interactions** from the rules the organization loaded: contraindicated ones among the items or with the patient's current medicines need `interaction_override_reason` (`409 interaction_contraindicated`); lesser ones return as `screening_warnings`. |
| (referral rules) | | A referral needs the patient's `data_sharing` consent or a `consent_override_reason` (`409 consent_required`); if the consent is later withdrawn the receiving side loses access (`403`), unless it went ahead on an override. `POST/GET /referrals/{id}/attachments`, `GET /referrals/{id}/attachments/{aid}`: PDF/JPEG/PNG up to 10 MB, content-sniffed, sending side attaches, both sides read, audited. The patient is sent a generic notice. |
| `PATCH /lab-parameters/{id}`, (parameters) | `lab-tests.manage` | `delta_percent`: a numeric result changing by more than this against the patient's last verified value in `LAB_DELTA_WINDOW_DAYS` (30) is flagged; verifying it needs `delta_reviewed` (`409 delta_review_required`). |
| (auto-verification) | | Off unless `LAB_AUTO_VERIFICATION=true` AND the test is marked `auto_verify`: every value inside the laboratory's own range, no delta flag, QC passing. Recorded as an automatic verification and audited. Anything else waits for a second person. |
| `POST/GET /lab-request-items/{id}/microbiology` | `lab-results.enter`; read: `lab-results.view` once verified | Culture and sensitivity for tests of kind `microbiology`: growth, Gram stain, organisms with antibiotic S/I/R (MIC, zone). Versioned, append-only; a correction needs a reason and a new verification. Growth from blood or CSF notifies the ordering clinician. |
| `POST /lab-request-items/{id}/outsource`, `GET /lab-outsourced`, `POST /lab-outsourced/{id}/received`, `/cancel` | `lab-samples.manage` | Tests sent to an outside laboratory, with tracking reference and expected date; `?overdue=1`. |
| `GET/POST /lab-instruments`, `POST /lab-instruments/{id}/results`, `GET /lab-instrument-results`, `POST /lab-instrument-results/accept`, `POST /lab-instrument-results/{id}/reject` | `lab-results.enter`; instruments: `lab-tests.manage` | Results an analyser (or its middleware) reports as plain JSON are **staged**, matched by accession number and parameter code. Accepting enters them through the normal path (received sample, QC, ranges, delta, second-person verification); an instrument can never verify. No analyser is connected. |
| `POST /invoices/{id}/credit-notes`, `GET /invoices/{id}/credit-notes`, `GET /credit-notes/{id}` | `billing.manage` | Credit lines of an issued invoice (never below zero; refund what was paid instead). Revenue, VAT and the discount share are reversed in the ledger; an invoice with credit notes cannot be voided. |
| (VAT) | | `FINANCE_VAT_PERCENT` and `FINANCE_VAT_CATEGORIES` (default: none). VAT is added on the discounted lines of the listed categories and posted to account 2100. |
| `POST/GET /deposits`, `POST /deposits/{id}/apply`, `POST /deposits/{id}/refund` | `payments.take`; refund: `refunds.approve` | Advance payments held as a liability (account 2200), applied to an issued invoice of the same patient as a payment (method `deposit`). `Idempotency-Key` required. Payments made from a deposit cannot be refunded as payments. |
| `PUT /insurers/{id}/prices`, `GET /insurers/{id}/prices`, `PUT /invoices/{id}/price-list` | `insurance.manage`; invoice: `billing.manage` | Per-payer service prices; a draft invoice can be priced from a payer's list (service lines only). |
| (claims) | | Policies carry `annual_deductible_minor` and `copay_fixed_minor`: the patient carries the deductible (once per policy year) and the fixed co-pay before the cover percentage applies. A claim can be made of `lines` (invoice items with amounts) and decided line by line (`lines` with `approved_minor` and `rejection_reason`). |
| `POST /claims/remittance/preview`, `POST /claims/remittance/apply`, `GET /claims/export?insurer_id=` | `insurance.manage` | Batch adjudication/settlement from a CSV (`claim_number, approved_minor, paid_minor, reference, rejection_reason, authorization_code`) or rows; preview shows what would happen and which rows are refused; each row stands alone. The export is the claims to send, as CSV. Nothing is sent to or read from an insurer. |
| `POST /pharmacy/sales/{id}/return`, `POST/GET /pharmacy/shifts`, `GET /pharmacy/shifts/current`, `POST /pharmacy/shifts/{id}/close` | `pharmacy.manage` | Partial returns (goods restocked or written off, refund share of discount and VAT, last return takes the remainder). Cash shifts: float in, cash counted out, variance explained. Counter sales now carry `discount_minor` (a large one needs a supervisor's password), optional VAT (`PHARMACY_VAT_PERCENT`) and are **posted to the ledger** (cash/bank, pharmacy revenue, discounts, VAT); voids and returns post the reverse. A paid counter sale cannot be billed on an invoice (`409 already_paid_at_counter`). |

## Documents, self-service, packages and integration additions

| Endpoint | Permission | Notes |
|---|---|---|
| `?format=html` on `payments/{id}/receipt`, `refunds/{id}/receipt`, `pharmacy/sales/{id}/receipt`, `prescriptions/{id}/document`, `referrals/{id}/letter`, `claims/{id}/form`, `lab-requests/{id}/report` | as for the JSON | The same record as a plain, escaped, print-ready HTML page (A4 print styles, amounts in naira). It is sent with a policy that allows inline styles only: no script, no outside file. The controller's access checks and audit entry run first, so a printed copy is exactly as authorised as the JSON. The browser's or app's print function makes paper or PDF; no PDF library is used. |
| `POST /public/booking-requests/reschedule` | none (reference + phone number) | The requester asks for another day or window. A confirmed offer is withdrawn and the request returns to `new`; at most `MARKETPLACE_MAX_VISITOR_RESCHEDULES` (2) changes; staff with `marketplace.manage` are notified in-app. A wrong reference or number is `404`, as for lookup. |
| (booking decisions) | | When staff confirm or decline a request, an SMS (reference and time only, never the note) is queued for the requester through the outbox. A staff reschedule of an appointment queues a message to the patient's own contact. Delivery needs a real provider (`messages:dispatch`, driver `http`/`mail`); with the default `log` driver messages are recorded as `logged`, never `sent`. |
| `PATCH /platform/plans/{code}` | `platform.plans.manage` | Price (kobo), billing interval, name; reason required; audited. Issued invoices keep their amount. |
| `GET /platform/subscription-invoices`, `POST .../{id}/paid`, `POST .../{id}/void` | `platform.subscriptions.manage` | Package invoices. `platform:bill-subscriptions` (daily 01:30) invoices each active subscription whose period ended (one invoice per period, catches up missed periods, free plans not invoiced) and advances the period. Payment is recorded by hand with a bank reference: nothing is collected online. Unpaid invoices show as `overdue` after `due_date`; nothing is switched off automatically. |
| `GET /organization/invoices` | `subscriptions.view` | The organization's own package invoices. |
| (package limits) | | New entitlement keys `max_facilities` and `max_users` (default packages: marketplace 1/5, Standard 1/25, Professional 5/200, Enterprise unlimited), enforced on `POST /facilities`, reactivating a facility and `POST /users` with `403 package_limit`. Closed facilities and non-active members do not count. A platform override per organization works as for the other keys. **Existing organizations on Standard with more than one facility cannot add another until upgraded or given an override.** |
| `tenant:export --encrypt` / `tenant:import` | command line | The finished export is encrypted file by file (AES-256-GCM, PBKDF2-SHA256 key from a passphrase of 16+ characters read from the environment variable named by `--passphrase-env`, default `TENANT_EXPORT_PASSPHRASE`, or asked for). `tenant:import` detects an encrypted export, decrypts to a private temporary folder, imports and overwrites that folder. A wrong passphrase, a changed, truncated or swapped file is refused. The passphrase is not stored: losing it loses the export. |

## Patient accounts, online booking and records

Patients have their own accounts and their own token (`auth:patient`). A staff token is refused on `/patient/*` and a patient token is refused everywhere else. Client shapes: `marketplace-web/src/lib/patient-types.ts`.

| Endpoint | Who | Notes |
|---|---|---|
| `POST /patient/register`, `/patient/login` | public | Register: `first_name, last_name, email, phone, date_of_birth, sex, password, consent, device_name`. 18 or over. Returns `{token, expires_at, account}`; the token lasts 14 days. Registration is limited to 10 per hour per address. |
| `GET/PATCH /patient/me`, `POST /patient/logout`, `/password`, `/close-account` | patient | Only the phone number can be changed. A password change signs out other devices. Closing is refused while bookings are open. |
| `GET /patient/facilities/{slug}/slots` | patient | Free times from the hospital's schedules (60 minutes to 60 days ahead). A doctor is named only if listed with consent and linked to the schedule. |
| `POST /patient/facilities/{slug}/bookings` | patient | `{slot_id, service_id, note?, consent}`. Holds the time. At most 5 open bookings. |
| `GET /patient/bookings/{ref}`, `POST .../cancel`, `.../pay`, `.../check-payment` | patient | `pay` returns `checkout_url`. The result always comes from the provider's server, never from the browser. |
| `GET /patient/appointments`, `/prescriptions`, `/bills`, `/lab-results` | patient | `{data, meta: {hospitals, limit}}`. Only from connected hospitals (own bookings are always shown). |
| `POST /patient/connect-code` | patient | One code at a time, 10 minutes, used once. |
| `GET/POST/DELETE /patients/{id}/app-access` | `patients.view` / `patients.update` | `{code, identity_checked, details_confirmed?}`. 409 `details_differ` when the name or date of birth does not match. |
| `GET /marketplace/booking-requests`, `POST .../{id}/decision` | `marketplace.manage`; `appointments.manage` for set times only | A set time needs no `confirmed_for`. `decline` also calls off a confirmed set time that has no appointment yet; after that, cancel the appointment and the booking follows. |
| `GET /marketplace/booking-requests/{id}/patient-matches`, `POST .../{id}/patient` | `appointments.manage` with `patients.view` or `patients.register` | `{mrn}`, `{patient_id}` or `{register_new, confirm_not_duplicate}`. Makes the appointment. |
| `GET /marketplace/booking-refunds`, `POST .../{paymentId}` | `refunds.approve` | Money to return, and recording that it was returned. An untouched deposit made from an online payment moves here when the visit is cancelled; if part was used on a bill, staff return the rest from the deposit. |
| `PUT /marketplace-profiles/{id}/online-booking` | `marketplace.manage` | `{online_booking}`. |
| `PUT /platform/marketplace/profiles/{id}/settlement-account` | `platform.marketplace.manage` | The hospital's own account at the payment provider. Audited. |
| `POST/DELETE /lab-request-items/{id}/release` | `lab-results.release` | Lets the patient see one verified result, or takes it back (`reason`). A corrected result is hidden until it is released again. |

Booking statuses: `unpaid` (30 minutes to pay) → `new` → `confirmed` or `declined`; also `cancelled`, `expired`. `outside_range` on a lab value is `true`, `false`, or `null` when there is no usual range. Payment: `unpaid`, `paid`, `refund_due`, `refunded`, `checking`.
