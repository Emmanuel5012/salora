# Database Design (Phase 0)

Engine: MySQL 8, InnoDB, `utf8mb4`. Naming: `snake_case`, plural table names. This document refines the table inventory in the brief; changes from the brief are listed in section 6.

## 1. Conventions

| Topic | Rule |
|---|---|
| Primary keys | `id CHAR(26)` ULID for tenant-owned and offline-capable tables; `BIGINT UNSIGNED` for global reference catalogues (ICD, specialties, insurers list) |
| Tenancy | `organization_id CHAR(26) NOT NULL` + index on every tenant-owned table; `facility_id` where the record belongs to one facility |
| Timestamps | `created_at`, `updated_at` (UTC, `TIMESTAMP(6)`); `created_by`, `updated_by` on clinical/financial tables |
| Soft deletes | Only on reference/admin data (e.g. departments, services). **Never** on clinical, financial, audit or ledger tables |
| Money | `BIGINT` minor units + `currency CHAR(3)` |
| Enums | `VARCHAR` + check constraint or lookup table, not MySQL `ENUM` (easier to evolve) |
| Sensitive fields | Encrypted cast; searchable identifiers store a `*_hash` blind index (HMAC-SHA256 with app key) |
| FKs | Always declared; `ON DELETE RESTRICT` by default; cascade only for pure child rows |
| Cross-tenant safety | Composite unique `(organization_id, id)` and composite FKs where a child must belong to the same tenant as its parent |

## 2. Table groups

Column lists are given for Phase 1 tables (to be built now); later phases list key columns and are finalized in their phase.

### 2.1 Platform and identity (Phase 1)

**organizations**: id, name, legal_name, slug (unique), type (`hospital_group|hospital|clinic|provider`), status (`pending|verified|suspended|closed`), country_code, timezone, default_currency, verified_at, dedicated_connection (nullable), created_at, updated_at.

**organization_settings**: id, organization_id, key, value (JSON), unique(organization_id, key). Branding lives here (logo path, colours).

**organization_domains**: replaced by `tenant_domains` (see section 16); the old table was empty and unused.

**users**: id, name, email (unique), email_verified_at, phone, password (bcrypt/argon2id), is_platform_staff, status, last_login_at, locked_until, failed_login_count, created_at, updated_at, deleted_at. A person is one user across organizations.

**organization_memberships**: id, organization_id, user_id, status, unique(organization_id, user_id). Spatie team id = organization_id.

**roles / permissions / model_has_roles / model_has_permissions / role_has_permissions**: Spatie tables with teams enabled (`organization_id` as team key). Platform roles use team id NULL under a separate guard.

**user_facilities**: membership_id, facility_id, is_primary. **user_departments**: membership_id, department_id.

**user_mfa_methods**: id, user_id, type (`totp|recovery`), secret (encrypted), confirmed_at, last_used_at.

**user_sessions** (maps to Sanctum tokens): id, user_id, token_id, device_name, ip, user_agent, last_active_at, revoked_at.

**login_logs**: id, user_id nullable, email_attempted, ip, user_agent, outcome, reason, created_at.

**access_grants**: id, organization_id, grantee_user_id, scope (`organization|facility|patient`), scope_id, reason, approved_by, starts_at, expires_at, revoked_at, kind (`support|break_glass|delegation`).

**staff_profiles / professional_credentials**: staff_profiles(id, membership_id, staff_no, job_title, ...), professional_credentials(id, staff_profile_id, body, licence_no_encrypted, issued_at, expires_at, verified_at, verified_by).

### 2.2 Facilities (Phase 1)

**facilities**: id, organization_id, parent_facility_id nullable, name, code (unique per org), type, address fields, location POINT SRID 4326 NULL, timezone, status.
**departments**: id, organization_id, facility_id, name, code, head_membership_id nullable. **wards / rooms / beds**: facility -> ward -> room -> bed, bed has status and is the unit of allocation. **services / facility_services**: global-or-tenant service catalogue and per-facility offering with price list link. **operating_hours**: owner (polymorphic: facility or department), weekday, opens, closes, closed flag, exceptions via date override rows.

### 2.3 Subscriptions (Phase 1)

**subscription_plans**: id, code, name, interval, price_minor, currency, limits (JSON), is_public. **subscriptions**: organization_id, plan_id, status, trial_ends_at, current_period_start/end, cancel_at. **subscription_items**: subscription_id, module_id/addon, quantity, price_minor. **modules**: code (unique), name, is_core. **organization_modules**: organization_id, module_id, enabled_at, source (`plan|addon|override`). **subscription_invoices / platform_payments**: platform-level billing, separate from patient finance.

### 2.4 Audit (Phase 1)

**audit_logs**: id (ULID), organization_id nullable, actor_user_id, actor_type, action, entity_type, entity_id, facility_id, ip, user_agent, request_id, justification nullable, occurred_at, prev_hash, hash. Hash = SHA-256 over canonical row + prev_hash within a per-organization chain; verified by an artisan command. **audit_log_changes**: audit_log_id, field, old_value (encrypted when sensitive), new_value. **platform_audit_logs**: same shape for platform-staff actions. Application DB user has INSERT/SELECT only on these tables.

### 2.5 Later phases (key shape)

- **Patients**: `patients` holds identity only (names, DOB, sex, status, `merged_into_id`). Identifiers, contacts, addresses are child tables. National ID / phone stored encrypted + hash for lookup. `patient_merge_history` records source, target, actor, approval, and a JSON snapshot of moved rows so a merge can be reversed.
- **Scheduling**: `doctor_schedules` (rules) -> `schedule_slots` (materialized) with `UNIQUE(slot_id)` on the occupying appointment; holds in `appointment_holds` with `expires_at`.
- **Clinical**: `clinical_notes` is a header; content lives only in `clinical_note_versions` (append-only, `version_no`, `signed_at`, `signed_by`, content hash). `clinical_amendments` references the version being amended; signed versions are immutable (enforced in service layer and by a DB trigger rejecting UPDATE/DELETE on signed rows).
- **Finance**: `financial_transactions` + `financial_transaction_lines` (debit/credit, account), immutable; `payments` has `UNIQUE(gateway, gateway_reference)` and `idempotency_key` for callback dedupe.
- **Inventory**: `stock_movements` is the ledger (item, batch, location, qty delta, reason, source doc); `stock_balances` is a derived table maintained in the same transaction and verifiable by recomputation.
- **Marketplace**: see ERD. Geo: `provider_locations.location POINT NOT NULL SRID 4326` with `SPATIAL INDEX`. `provider_verifications` stores documents and reviewer decisions; `healthcare_providers.verified_status` is written only by the verification service. Sponsored placement is a separate `listing_promotions` table (not a column on verification).
- **Insurance**: `insurance_provider_networks` says a provider *accepts* an insurer. `insurance_coverage_rules` and `insurance_authorizations` decide *coverage*. The API exposes them separately so acceptance is never presented as coverage.
- **Sync**: `sync_events` unique on (device_id, event_id).

## 3. Indexing strategy

- `(organization_id, <lookup columns>)` composite indexes on tenant tables; tenant column first.
- Spatial indexes on location POINT columns.
- Fulltext or an external search engine (Meilisearch/OpenSearch) for provider/test search; start with MySQL FULLTEXT and revisit at the Phase 8 load test.
- Unique constraints for business rules (slot occupancy, payment reference, idempotency key, MRN per facility).

## 4. Integrity rules checked by tests

1. No tenant row references a parent in another tenant.
2. Every `financial_transactions` row balances.
3. `stock_balances` equals the sum of `stock_movements`.
4. Signed clinical note versions are unchanged after any operation.
5. Audit hash chain verifies end to end.
6. One appointment per slot, enforced under concurrent inserts.

## 5. Migrations and seeders

Migrations per module under `app/Modules/<Name>/Database/Migrations`. Seeders: permission catalogue, role templates, modules, subscription plans, specialties, ICD-10 (licensed/public subset loaded by importer), and clearly flagged demo data (`is_demo = true`) that is excluded when `APP_ENV=production`.

## 6. Changes from the brief's inventory

- Added `organization_memberships` (needed for per-organization roles; the brief's `user_roles` is replaced by Spatie's team-aware tables).
- `user_roles` -> Spatie `model_has_roles`; `role_permissions` -> `role_has_permissions`.
- Marketplace gets a `healthcare_providers` supertype with 1:1 profile tables, rather than duplicated address/contact columns per profile.
- `saved_hospitals` generalised to `saved_providers`.
- Added `listing_promotions` to keep sponsored placement separate from verification.
- Pharmacy catalogue and inventory items share one product master where possible (`medications` extends `inventory_items`) to avoid duplicate stock structures.

## 7. Phase 2 as built

- `patients` is demographics only; sensitive identifiers live in `patient_identifiers` (encrypted `value` + HMAC `value_hash`, unique per organization and type). Phone numbers are matched through `phone_hash` (normalised so `+234 803...` equals `0803...`).
- Every patient child table carries a **composite foreign key** `(organization_id, patient_id) -> patients (organization_id, id)`, so a row can never reference another tenant's patient, even through raw SQL. Same pattern for appointments, queues, queue entries and waiting-list entries.
- MRNs come from `document_sequences` (atomic increment inside the registration transaction).
- `schedule_slots.appointment_id` is UNIQUE and slots are claimed with a single conditional `UPDATE ... WHERE status = 'open'`; zero rows updated means the slot was taken. This is what prevents double booking, independent of any client-side check.
- `appointment_history` and `patient_merge_history` are append-only. `patient_merge_history.moved` stores the id of every re-pointed row so a merge can be reversed.
- Audit rows for PHI models record changed field names but mask values (`[phi]`).
- Design changes from the original inventory: `queues`/`queue_entries` gain `queue_date` + `ticket_number` (unique per queue and day); `appointment_waitlist` added; `patient_insurances` moves to Phase 6; `appointment_services` is deferred until services are priced (Phase 6).

## 8. Phase 3 as built

- `clinical_notes` is a header; text lives only in `clinical_note_versions`, signatures in `clinical_note_signatures`, corrections in `clinical_amendments`. All three, plus `medication_administrations` and `nursing_handovers`, are **append-only at the database level** (`App\Support\Database\AppendOnly` installs UPDATE/DELETE-rejecting triggers on MySQL and SQLite). The application cannot rewrite history even through raw SQL.
- A version number is unique per note, so two concurrent edits cannot both become version N; the API also requires the client's `base_version_no`.
- Each version stores `prev_hash` and `content_hash = sha256(prev_hash | version_no | plaintext)`; the chain is verifiable per note.
- Clinical free text (complaints, notes, handover summaries, referral reasons, follow-up instructions) is encrypted at rest with application-level encryption.
- `diagnosis_catalogue` is a global table keyed by `(system, code)` so ICD-10 and ICD-11 can coexist. It ships a small **starter sample only**; load the official release with `php artisan salora:import-diagnoses`.
- Deviation from the original inventory: there is no generic `clinical_orders` table. Laboratory and imaging orders (Phase 4) are their own request tables tied to encounters, which avoids a duplicate order abstraction. `medical_histories`/`patient_conditions` remain the Phase 2 patient tables.
- Index and constraint names are kept under MySQL's 64-character limit (explicit names where Laravel's generated name is longer).

## 9. Phase 4 as built

- Laboratory: `lab_test_categories`, `lab_tests`, `lab_test_parameters`, `lab_reference_ranges` (all per organization), `lab_requests` -> `lab_request_items` (test name and price are **snapshotted**, so catalogue edits never rewrite past orders) -> `lab_samples` (+ append-only `lab_sample_events`), `lab_results`, `lab_result_verifications`, `critical_result_alerts`, `lab_quality_controls`.
- **Lab ordering columns and panels:** `lab_requests.request_number` (unique per organization), `duplicate_override_reason` (encrypted); `lab_request_items.cancel_reason`, `due_at`; `lab_results.comment` (encrypted); `lab_panels` + `lab_panel_tests` (order sets; ordering copies the tests onto the request). Numbers and due times are null on rows created before the columns existed.
- `lab_results`, `lab_result_verifications`, `lab_sample_events` and `lab_quality_controls` are append-only at database level. A corrected result is a new row with `supersedes_id`; "current results" are the rows nobody supersedes. Values are encrypted at rest.
- Radiology: `imaging_services`, `imaging_requests` (indication encrypted, price/service snapshot), `imaging_studies` (unique per request; `dicom_study_uid` for PACS readiness), `imaging_files`, `imaging_reports`, and append-only `imaging_report_versions` / `imaging_report_signatures`.
- Every table uses composite `(organization_id, ...)` foreign keys; explicit short constraint names keep MySQL's 64-character limit.
- Deviations from the original inventory: `lab_reference_ranges` carry both normal and critical limits; `critical_result_alerts` and a `lab_result_verifications` log were added; imaging has one service per request (order several services as several requests); `diagnostic_*` marketplace tables are unchanged (Phase 8).

## 10. Phase 5 as built

- **Stock ledger.** `stock_movements` (auto-increment id, signed `quantity_delta`, reason, reference) is append-only at database level. `stock_balances` (one row per batch and location) is derived and updated in the same transaction. Decrements are a single `UPDATE ... WHERE quantity >= n`; a trigger (`NonNegative`) additionally rejects any negative balance. `InventoryService::reconcile()` recomputes balances from the ledger and reports disagreements.
- Every stock row has a batch: items that are not batch-tracked share an implicit `DEFAULT` batch. `inventory_batches` carries `expiry_date`; medicines are always expiry-tracked.
- **Medications sit on inventory items** (`medications.inventory_item_id`, unique), so stock structures are not duplicated. `medication_ingredients` (lower-case names) drive allergy and interaction matching; `medication_interactions` stores one row per alphabetical ingredient pair and is empty until the organization loads rules.
- **Procurement documents:** purchase requests and orders are mutable while open (status, audited); goods-received notes and their lines, stock adjustments and movements are immutable. PO and GRN numbers come from `document_sequences`.
- **Dispensing records** (`dispensations`, `dispensation_items`) and `prescription_verifications` are append-only. A dispensation has no stored total: totals are derived from line quantity x the unit-price snapshot, so billing (Phase 6) cannot disagree with what was supplied.
- **OTC sale records:** `dispensations.sale_number` (unique per organization), `payment_method`, `payment_reference`, `paid_minor` are written when the sale is made (the table is append-only). `dispensation_voids` (append-only, unique per dispensation) holds a void: reason, disposition (restock|write_off), refund method/reference/amount, who and when. Restocking adds `sale_return` rows to `stock_movements`. None of this is a ledger posting.
- `prescription_items` has `stopped_at`, `stopped_by` and `stop_reason` (encrypted): one medicine can be ended while the rest of the prescription goes on. `admissions.ward_encounter_id` is the visit that was opened for orders during a stay (ADR-094).
- Prescriptions gained `dispensing_facility_id`; `prescription_items.medication_id` changed from an unused bigint to a ULID reference into the formulary.
- Deviations from the original inventory: no separate `pharmacy_stock`/`medication_batches` tables (batches are inventory batches); `stock_adjustments` is its own immutable table; returns of dispensed medicines are not modelled yet.

## 11. Phase 6 as built

- **Invoices** (`invoices`, `invoice_items`) are mutable while `draft`; issuing assigns the number (from `document_sequences`) and freezes them. Items snapshot description, quantity and unit price. `invoice_items.source_key` (`lab_request_item:<id>` etc.) is unique per organization so one billable thing is on one live invoice; voiding clears the keys so it can be billed again. `invoices.paid_minor` (payments minus approved refunds) and `insurer_minor` (currently allocated to insurer claims) are denormalised and kept in step inside the same transaction and row lock; `reconcile` proves them against the ledger.
- **General ledger:** `ledger_accounts` (a starter hospital chart created on first use, codes 1000, 1010, 1200, 1210, 4000-4500, 4900), `journal_entries` and `journal_lines` are **append-only** (database triggers). Every entry balances (checked in code, and by `LedgerService::verify()`; on MySQL a CHECK also forces one-sided lines) and has a unique idempotency key. Mistakes are corrected by a reversing entry (`reverses_entry_id`, unique). Posting rules: issue = Dr patient receivable, Dr discounts, Cr revenue by line category; payment = Dr cash (1000) or bank/gateway clearing (1010), Cr patient receivable; refund = the reverse; claim submit = Dr insurer receivable, Cr patient receivable; adjudication shortfall, close-short = the reverse of that part; settlement = Dr bank, Cr insurer receivable.
- **Payments** (`payments`) are append-only receipts with a unique per-organization receipt number and `idempotency_key`. Online attempts live in `payment_intents` (globally unique `reference`, because callbacks arrive without tenant context; a `payments.intent_id` unique index lets an intent become at most one payment). `refunds` are requests that a different user approves.
- **Insurance:** `insurers`, `patient_policies` (encrypted member number + blind index, coverage percent, validity dates), `claims` (draft, submitted, adjudicated, rejected, settled, closed, cancelled), `claim_settlements` (append-only, unique remittance reference per claim).
- **Pre-authorizations and resubmission:** `pre_authorizations` (number unique per organization, `description` encrypted, status requested|approved|declined|cancelled with an expiry date, approved amount and authorization code); `claims.pre_authorization_id`, `resubmission_of` (unique: a rejected claim is resubmitted once), `resubmitted_as`, `resubmission_note`, `resubmission_count`; `insurers.requires_preauth`, `insurers.filing_days`.
- Money is integer minor units everywhere; line totals are quantity (3 decimals) x unit price, rounded half up with bcmath and refused if they round to zero or exceed 100,000,000,000.
- **Refund numbers and payouts:** `refunds.refund_number` (unique per organization, assigned at approval), `payout_status` (pending|paid), `payout_method`, `payout_reference`, `paid_out_by`, `paid_out_at`. The ledger entry is posted at approval; the payout columns are an operational record only.
- **Clinical workflow columns:** `encounter_diagnoses.status_reason/status_changed_by/status_changed_at`; `prescriptions.prescription_number` (unique per organization), `valid_until`, `replaces_prescription_id`, `duplicate_override_reason`; `referrals.referral_number` (unique per organization), `status_reason`, `outcome` (encrypted), `responded_by/at`, `closed_at`. Numbers and expiry are null on rows created before the columns existed.
- Not modelled yet: tax (VAT), credit notes, deposits/advance payments, price lists per payer, cash-drawer shifts, multi-currency, month-end period close, a manual journal UI, point-of-sale invoices for anonymous walk-in pharmacy sales.

## 12. Phase 7 as built

- **Beds:** `beds.status` moves available -> occupied by ONE conditional `UPDATE ... WHERE status = 'available'`, so two simultaneous admissions cannot share a bed. `admissions.active_key` holds the patient id while admitted and is unique, so a patient cannot occupy two beds. `bed_events` (assigned/vacated) is append-only and is the bed history.
- **Emergency:** `ed_visits` allow an unknown patient (`patient_id` null plus a description) that is identified later. `ed_triage_assessments` is append-only (every reassessment is kept; findings are encrypted); the visit holds the latest category. `ed_visits.encounter_id` is the visit that notes and orders are written on; it is empty until the first of them.
- **Theatre:** `surgical_cases` with overlap prevention under a row lock on the theatre; `case_checklists` (WHO sign-in / time-out / sign-out) is append-only with one row per phase per case.
- **HR:** `staff_profiles` (one per membership; licence number encrypted), `shifts`, `leave_requests`, `attendance_events` (append-only). There is no payroll.
- Not modelled yet: bed-day charges flowing to billing automatically (use a `bed` billable service and a manual line for now), ward rounds and nursing handover per ward, theatre inventory and implant tracking, anaesthesia records, recovery-room stage, ED resuscitation records, appraisals, training, payroll, leave balances and public holidays. (Deaths: see `death_records` below.)
- **Deaths:** `death_records` (patient, facility, optional encounter/admission/ED visit, `died_at`, place, `cause_of_death` encrypted, certifying user, `effects` counts). `active_key` = patient id while the record stands and null once reversed, with a unique index, so a patient has at most one standing record and a reversed one is kept. Recording sets `patients.status = 'deceased'` and `deceased_at`.
- **Wards and theatre:** `wards.daily_rate_minor`; `bed_day_charges` (one row per admission and day, unique); `ward_rounds` (`open_key` unique: one open round per ward) and `ward_round_entries`; `ward_handovers` and `ward_handover_items`; `anaesthesia_records` (one per case), `anaesthesia_events` (append-only); `recovery_records` (one per case), `recovery_observations` (append-only); `case_implants` (indexed by serial and lot); `case_supplies` (append-only, one row per batch); `ed_resuscitations` (`open_key` unique) and `ed_resus_events` (append-only); `ed_visits.died_at/cause_of_death/death_certified_by`.
- **Communication:** `user_notifications`, `outbound_messages` (recipient and body encrypted; `dedupe_key` unique per organization), `staff_messages` (body encrypted).

## 13. Phase 8 as built

- `marketplace_profiles` (one per facility, global unique `slug`; public content is copied here deliberately; `status` draft/pending_review/published/rejected/suspended, `verified` set by the platform), `marketplace_services`, `marketplace_providers` (needs recorded consent; no licence number column), `booking_requests` (name, phone, note encrypted; `phone_hash` blind index; globally unique `reference`; `purged_at`).
- Public queries use `withoutGlobalScopes()` on these tables only and are restricted by `MarketplaceProfile::listed()` (published + active organization + unexpired `marketplace` module).
- Booking requests are retained 14 days if unanswered and personal details are erased 90 days after closing.

## 14. Phase 9 as built

- `marketplace_medicines` (opt-in list per listing; `public_name` and `requires_prescription` copied when listed; `status` and `checked_at` refreshed by the scheduled job from `stock_balances`). `marketplace_services` gained `prep_instructions` and `turnaround_hours`.

## 15. Phase 10 as built (server side)

- `sync_devices` (user, name, approved facilities, status, bound Sanctum token id, last contact, clock offset), `sync_changes` (auto-increment id = the cursor; org, facility, entity type and id, encrypted allow-listed JSON snapshot; pruned after 5 days), `sync_mutations` (unique `(organization_id, device_id, client_mutation_id)`: the idempotency record), `sync_conflicts` (encrypted client payload and server state, open/resolved), `sync_state` (per-organization prune watermark).


## 16. Deployment and integration tables (domains and gateway tables built; publication and booking tables still proposed)

**Built so far:** `tenant_domains`, `deployment_instances`, `deployment_environments`, `integration_connections` (with `client_id`, `last_sequence`, `queue_depth`), `integration_credentials`, `integration_events` (with `expires_at`, `processed_at`), `integration_webhooks`, `integration_delivery_logs`, `integration_sync_checkpoints`, `integration_conflicts`, and `integration_idempotency_keys` (an addition to the design), `provider_public_profiles` (status also allows `withdrawn`) and `provider_service_publications`, `provider_booking_requests` (a separate table from `booking_requests`, which is bound by composite foreign keys to local listings) and `booking_request_history` (append-only; written for provider requests only so far). The gateway tables are deliberately not tenant-scoped: access is by connection, and every query filters by it.

The tables, columns and constraints are specified in `DEPLOYMENT_ARCHITECTURE.md` section 9. This section records how they relate to what exists. `organization_domains` is renamed `tenant_domains` (it is empty and unused). Everything else is new except where noted.

```mermaid
erDiagram
  organizations ||--o{ tenant_domains : has
  organizations ||--o{ integration_connections : has
  organizations }o--|| deployment_instances : runs_on
  deployment_instances ||--o{ deployment_environments : has
  deployment_environments ||--o{ tenant_domains : serves
  deployment_environments ||--o{ integration_connections : hosts
  facilities ||--o{ tenant_domains : "optional mapping"
  integration_connections ||--o{ integration_credentials : authenticates_with
  integration_connections ||--o{ integration_events : "outbox and inbox"
  integration_connections ||--o{ integration_webhooks : delivers_to
  integration_connections ||--o{ integration_sync_checkpoints : tracks
  integration_connections ||--o{ integration_conflicts : raises
  integration_events ||--o{ integration_delivery_logs : attempts
  integration_connections ||--o{ provider_public_profiles : publishes
  provider_public_profiles ||--o{ provider_service_publications : lists
  booking_requests ||--o{ booking_request_history : records
```

Conventions that carry over: ULID primary keys; `organization_id` with composite foreign keys wherever a row belongs to a tenant; append-only tables (`integration_delivery_logs`, `booking_request_history`) protected by the same database trigger used elsewhere, and `integration_events` allowed to change only status, attempts and acknowledgement fields; secrets stored as hashes or encrypted, never in logs. `provider_public_profiles` and `provider_service_publications` are **central** data (the published public copy) and are read by the public API without any tenant context, exactly as the existing `marketplace_*` tables are.

## Later additions
- **Death follow-ups:** `death_certificates` (causes encrypted, one standing per death via `active_key`), `mortuary_cases` (one live case per death) and append-only `mortuary_events`.
- **Nursing and HR:** `fluid_entries`, `nursing_assessments` (answers stored with the score); `public_holidays`, `leave_entitlements`, `training_courses`, `training_records`, `appraisals` (text encrypted).
- **Prescribing and referrals:** `prescriptions.repeats_allowed/repeats_remaining/repeat_*` (a prescription is repeated once: unique `repeat_of_id`); `referrals.consent_basis`, `consent_override_reason` (encrypted); `referral_attachments`.
- **Laboratory:** `lab_test_parameters.delta_percent`, `lab_results.delta_*`, `lab_tests.kind/auto_verify`, `lab_result_verifications.auto/delta_reviewed`; append-only `micro_reports`, `micro_isolates`, `micro_susceptibilities`; `lab_outsourced`; `lab_instruments`, `lab_instrument_results` (staging).
- **Finance:** `invoices.credited_minor/taxable_minor/vat_minor/vat_rate_percent/price_list_insurer_id`; `credit_notes`, `credit_note_lines`; `patient_deposits`, `deposit_applications`; `insurer_service_prices`; `patient_policies.annual_deductible_minor/copay_fixed_minor`; `claims.deductible_applied_minor/copay_applied_minor`; `claim_lines`. Chart accounts 2100 VAT payable and 2200 Patient deposits held.
- **Counter sales:** `dispensations.gross_minor/discount_*/vat_minor/approved_by/shift_id`; `cash_shifts` (one open per person per facility); append-only `dispensation_returns` and `dispensation_return_lines`; `dispensation_voids.shift_id/approved_by`.

- **Patient portal** (`2026_02_27`): `patient_accounts` (global, personal details encrypted), `patient_connect_codes` (hashed), `patient_account_links` (account to patient record, per organization), `booking_payments`, `lab_result_releases` (bound to one verification); `booking_requests.patient_account_id/slot_*/price_minor/pay_before/appointment_id`; `marketplace_profiles.online_booking/settlement_account`, `marketplace_services.online_price_minor`, `marketplace_providers.membership_id`; `schedule_slots.status` gains `held`.
