# Software Requirements Specification (summary, Phase 0)

Version 0.1, 2026-12-12. Source: the master product brief. Requirement IDs are stable; each is tied to a roadmap phase and a test area.

## 1. Scope

A multi-tenant SaaS Hospital Management System, a public Healthcare Discovery Marketplace, and a Provider Network, on shared identity and APIs, deployable in cloud and hybrid (edge) modes.

## 2. Actors

Platform: Super Admin, Platform Admin, Support Admin, Platform Finance Admin, Security Admin, Integration Admin.
Hospital: Organization Owner, Hospital Administrator, Facility Manager, Medical Director, Department Head, Doctor, Nurse, Receptionist, Pharmacist, Lab Scientist/Technician, Radiologist, Accountant, Cashier, HR Officer, Inventory Manager, Insurance Officer.
Marketplace: Patient, Guardian, Independent Provider, Pharmacy/Lab/Diagnostic/Home-care/Telemedicine administrators, Ambulance Operator.

## 3. Functional requirements

| ID | Area | Requirement | Phase |
|---|---|---|---|
| FR-PLT-01 | Platform | Create, verify, suspend organizations; manage facilities and branches | 1 |
| FR-PLT-02 | Platform | Subscription plans, renewals, optional paid modules, module gating | 1 |
| FR-IAM-01 | Identity | Roles per organization; same user may hold different roles in different organizations | 1 |
| FR-IAM-02 | Identity | Permissions at organization, facility, department and resource level | 1 |
| FR-IAM-03 | Identity | Platform staff have no implicit clinical access; support access is justified, time-limited, audited | 1 |
| FR-IAM-04 | Identity | MFA, lockout, session management, break-glass with justification and retrospective review | 1 |
| FR-AUD-01 | Audit | Tamper-evident audit of writes and sensitive reads | 1 |
| FR-PAT-01..10 | Patients | Registration, identifiers, contacts, guardians, documents, allergies, conditions, consents, alerts, search, duplicate detection, audited merge | 2 |
| FR-APT-01..07 | Scheduling | Schedules, slots, walk-ins, requests, confirm/reschedule/cancel, waiting list, queue, check-in, reminders, no-show tracking | 2 |
| FR-EMR-01..08 | Clinical | Encounters, notes with versions/signatures/amendments, vitals, ICD-10 diagnoses, orders, prescriptions, referrals, discharge summaries | 3 |
| FR-NUR-01 | Nursing | Assessments, observations, MAR, handovers, fluid charts, care plans, tasks | 3 |
| FR-LAB-01..06 | Laboratory | Catalogue, requests, sample tracking, result entry and verification, reference ranges, flags, critical notifications, QC | 4 |
| FR-RAD-01 | Radiology | Catalogue, requests, scheduling, reports with radiologist verification, PACS readiness | 4 |
| FR-PHA-01..06 | Pharmacy | Catalogue, prescription verification, dispensing, interaction and allergy alerts, batches, expiry | 5 |
| FR-INV-01 | Inventory | Ledger-based stock, procurement, GRN, adjustments, reorder alerts | 5 |
| FR-FIN-01..06 | Finance | Invoices, payments, allocations, refunds, credit notes, discounts, double-entry, idempotent gateway callbacks, NGN + multi-currency | 6 |
| FR-INS-01 | Insurance | Insurers, plans, membership, eligibility, authorizations, claims, remittances, reconciliation | 6 |
| FR-ADM-01 | Admissions | Admission, bed allocation/transfer, ward rounds, discharge | 7 |
| FR-EMG-01 | Emergency | Registration, triage, observations, orders, disposition | 7 |
| FR-THE-01 | Theatre | Schedules, cases, checklists, anaesthesia, post-op | 7 |
| FR-HR-01 | HR | Employees, contracts, credentials, shifts, attendance, leave, training | 7 |
| FR-COM-01 | Communication | Notifications, email, SMS, push, internal messaging, critical alerts | 2 onward |
| FR-RPT-01 | Reporting | Tenant- and permission-scoped reports and dashboards | per phase |
| FR-MKT-01..10 | Marketplace | Discovery for hospitals, doctors, pharmacies, diagnostic centres, labs, ambulance, home care, telemedicine, packages, insurance | 8, 9 |
| FR-BKG-01 | Booking | Instant and request-based booking, holds, idempotency, status history, cancellation, refunds | 8 |
| FR-PRV-01 | Providers | Onboarding, verification, dedicated portals; no HMS subscription required | 8 |
| FR-GEO-01 | Search | Spatial search with SRID 4326 index; works without GPS permission; swappable map provider | 8 |
| FR-SYN-01 | Sync | Device registration, idempotent events, checkpoints, conflict handling, recovery | 10 |
| FR-INT-01 | Integration | Adapter boundaries for FHIR, analyzers, PACS, insurers, payments, SMS, email, video, dispatch | each phase |

## 4. Safety-critical and integrity requirements

- **SC-01** Emergency UI must tell users to call local emergency services and must not imply online booking is a substitute. Ambulance availability is shown only when an operator supplies fresh data; otherwise "availability unknown".
- **SC-02** Medication availability is labelled with the age of the stock data and never presented as guaranteed.
- **SC-03** Insurance "accepted" is never shown as "covered"; coverage needs plan-level rules or an authorization.
- **SC-04** "Verified" is set only by the verification workflow, never by payment or plan.
- **SC-05** Reviews, prices, credentials and availability are never fabricated; demo data is flagged and excluded in production.
- **SC-06** Public marketplace endpoints expose no patient data.
- **SC-07** Signed clinical records and financial/inventory ledgers are append-only.

## 5. Non-functional requirements (targets to validate, not guarantees)

| ID | Target |
|---|---|
| NFR-01 | 99.9% monthly cloud availability |
| NFR-02 | p95 API latency < 500 ms under agreed test load |
| NFR-03 | 1,000 concurrent users benchmark |
| NFR-04 | RPO 15 min, RTO 4 h |
| NFR-05 | WCAG 2.1 AA colour contrast and keyboard accessibility |
| NFR-06 | Multi-currency, multi-timezone, localization-ready from the first migration |
| NFR-07 | Encryption in transit and at rest; encrypted backups with restore drills |

## 6. Compliance posture

Designed with the Nigeria Data Protection Act 2023 and NDPC requirements in mind (consent, access, correction, portability, retention, deletion where lawful, breach management, processor controls). Implementing these features does not by itself make a hospital compliant; policies need review by qualified legal and clinical professionals.

## 7. Assumptions

See [DECISIONS.md](DECISIONS.md).
