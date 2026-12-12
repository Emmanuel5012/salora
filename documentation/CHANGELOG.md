# Changelog

## Unreleased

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
