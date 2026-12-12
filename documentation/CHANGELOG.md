# Changelog

## Unreleased

### Phase 3: clinical records
- Encounters with encrypted complaint/symptoms, facility-scoped access, break-glass read-only access, and an open/completed/cancelled lifecycle.
- Clinical notes that are never silently overwritten: append-only versions (DB triggers), stale-edit protection (409), author-only signing, signatures over a content hash, amendments with a reason, verifiable hash chain.
- Vital signs (plausibility validation, BMI, entered-in-error instead of delete), ICD-10 diagnosis catalogue (starter sample + importer, ICD-11 ready), prescriptions with recorded-allergy screening and audited overrides, referrals.
- Nursing: care plans and tasks, SBAR handovers, medication administration record with corrections as new rows.
- Hospital Administrator template no longer reads clinical content.
- MySQL run of the whole suite found and fixed an over-long index name; audit tamper tests now cover MySQL triggers.

### Phase 2: patients, appointments, queues
- Patients: registration with per-organization MRNs, encrypted identifiers + blind-index lookup, contacts, addresses, guardians, consents, allergies, conditions, alerts, documents (private storage, sniffed mime types).
- Duplicate detection (identifier / phone+DOB / name+DOB) with block-or-confirm registration; audited, reversible-by-record patient merge.
- Clinical history gated by a care relationship; break-glass grants now honoured (read-only, audited).
- Scheduling: doctor schedules -> UTC slots, atomic slot claiming, instant and request-based booking, confirm/reschedule/cancel/no-show state machine with history, check-in, walk-ins, queues, waiting list (offers, never auto-books).
- Audit log can now mask PHI values (`auditClear`): it records that a field changed without copying patient data.
- 40 new tests (92 total).

### 2026-12-12: Phase 0
- Repository reset to an empty state; new git repository initialised.
- Added architecture, decisions, requirements, database design, ERD, API outline, roadmap and README.
