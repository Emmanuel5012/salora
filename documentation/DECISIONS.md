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

## Phase 5 decisions (made autonomously, easy to reverse)

- **ADR-024 No bundled drug-interaction data.** Interaction knowledge is licensed clinical content. The software ships none; an organization (or its pharmacy committee) loads its own rules and must record the source. An empty rule table means "no configured rule matched", never "no interaction exists". Severity handling: `contraindicated` and any allergy match need a written reason (15+ characters), `major` needs acknowledgement, `moderate`/`minor` are shown only.
- **ADR-025 Allergy screening is by ingredient for formulary items, by name for free text.** It cannot detect drug-class cross-reactivity (an amoxicillin prescription does not match a "penicillin" allergy unless the formulary ingredient list or the recorded allergen says so). This remains a limitation until a licensed drug database is chosen.
- **ADR-026 Verification before dispensing.** Only a pharmacist (`prescriptions.dispense`) can verify; every item must be linked to a formulary medication; an allergy recorded after verification is re-checked at dispensing.
- **ADR-027 Controlled medicines.** A second person (different, active, pharmacy staff at the facility) must witness every supply and **confirm by typing their own password** in the same request, so a dispenser cannot name a colleague who is not there. Wrong confirmations are audited (outside the refused transaction) and throttled to 5 per 5 minutes per witness. This is password re-authentication at the dispensing terminal; a PIN or MFA-based co-sign step would be stronger and is a candidate for hardening. A national controlled-drug register format is not implemented; the witness is recorded on each dispensed line.
- **ADR-028 Separation of duties in procurement.** Requesters cannot approve their own request, creators cannot approve their own order. The Hospital Administrator template holds both `inventory.manage` and `procurement.approve`, so two different administrators are needed.
- **ADR-029 Starter plan includes inventory.** Pharmacy cannot operate without stock, so `inventory` moved into every plan.
- **ADR-030 Money.** Order totals and prices are integer minor units; quantities are `decimal(14,3)` handled with bcmath. Dispensation totals are derived, not stored.
- **Not yet built in Phase 5:** returns/reversals of dispensed medicines, patient counselling records, stock-take (cycle count) sessions, supplier price lists, barcode scanning, expiry-based automatic purchase suggestions, and the customer-facing medicine availability feed for the marketplace (Phase 8).

## Independent security review of Phase 5 (fixed)

A separate reviewer read the Phase 5 code. Tenant isolation and ledger integrity came back clean. Fixed:

- A purchase order could consume an approved request from another facility: the request must now belong to the order's facility.
- The controlled-medicine witness was just a membership id typed by the dispenser: the witness must now confirm with their own password (ADR-027).
- Allergy screening keyed items by name, so two items with the same name could hide an allergy: screening is now per item.
- A pharmacist could replace a medicine the prescriber had chosen (e.g. swap a controlled drug for a non-controlled one) while "linking" it: linking is now only allowed for unlinked items.
- Races: cancelling a prescription vs dispensing, cancelling/approving a purchase order vs receiving goods, and two approvers deciding one request now serialise on a row lock.
- Float and exponent quantities (`1e-5`, `0.0004`) could crash order creation or create zero-quantity lines: quantities are normalised to 3 decimals and anything under 0.001 is refused everywhere.
- The reconcile report ignored facility scoping; over-the-counter allergy overrides were not audited; goods were valued at the receiver's claimed unit cost (now always the order price); retired stock locations and withdrawn medicines were not refused.
- A refused dispense used to roll back its own "witness failed" audit entry; it is now written outside the transaction.
- Two tests were flaky (random ciphertext containing short strings); they are now deterministic.

## Phase 6 decisions (made autonomously, easy to reverse)

- **ADR-031 No payment provider is connected.** `PaymentGateway` is a contract. The only implementation, `generic`, authenticates callbacks with an HMAC-SHA256 of the raw body (`X-Signature`, secret `FINANCE_WEBHOOK_SECRET`) so the callback pipeline is real and tested. It is OFF unless `FINANCE_GATEWAY=generic`. A Paystack or Flutterwave adapter needs the organization's own account and keys, written against the provider's documentation and verified in its sandbox; none of that has been done.
- **ADR-032 Callbacks never guess.** A verified success is applied only if the amount and currency match the intent and the invoice can still take it. Anything else (amount mismatch, invoice changed or voided, success after a failure or cancellation) is parked as `needs_review` and audited; a person with `refunds.approve` applies or dismisses it. Parked money blocks voiding the invoice and is counted in `reconcile`.
- **ADR-033 Idempotency.** Counter payments require an `Idempotency-Key`; gateway callbacks are idempotent through the intent's state under a row lock, with a unique index as backstop. Ledger entries carry unique idempotency keys.
- **ADR-034 Ledger corrections are reversals.** Journal rows cannot be updated or deleted. Void, refund and claim adjustments post counter-entries.
- **ADR-035 Separation of duties.** Refunds are decided by someone other than the requester; discounts over 10% need `refunds.approve` (configurable). Cashiers take payments but cannot create invoices; accountants build invoices but cannot take payments. Left as designed: one Insurance Officer can create, submit, adjudicate and settle a claim (small organizations rarely have two), and an Accountant holds both `billing.manage` and `refunds.approve`.
- **ADR-036 Insurance is bookkeeping, not integration.** No eligibility checks, e-claims submission or remittance import. Staff record the payer's decisions; the ledger follows the money.
- **ADR-037 Billing reads the other modules' price snapshots.** It shows billing staff the test, study or medicine name on each line (needed for an itemised bill), not results or clinical notes. Walk-in pharmacy sales with no patient cannot be invoiced (they are paid at the counter and are not in the ledger yet).
- **Not yet built in Phase 6:** see section 11 of DATABASE_DESIGN (tax, credit notes, deposits, payer price lists, shifts, multi-currency, period close), plus real gateway adapters, automatic refund payouts, invoice PDFs, patient statements and notifications.

## Independent review of Phase 6 (fixed)

The money paths (payments, refunds, voids, claims, reconcile) came back clean on row locking and ledger consistency. Fixed:

- A line that rounds to zero (e.g. 0.001 x 100) made issuing the invoice crash with a 500; such lines, and absurdly large ones, are now refused.
- A discount agreed at 10% survived removing an item and became 30%, bypassing the approval rule. Changing the lines now clears the discount, and issuing re-checks the rule for the issuer.
- A success callback arriving after a failure (or after cancelling the checkout) was dropped silently; it is now parked for review, and a resolve endpoint exists. Parked or pending payments block voiding; abandoned checkouts can be cancelled.
- An insurer that paid less than it approved left the claim open forever and the invoice stuck; `close` returns the unpaid remainder to the patient.
- Voiding an invoice and submitting a claim locked rows in opposite orders (possible deadlock); the order is now always invoice, then claim.
- Smaller: date-only `to` filters dropped the last day; claims against an inactive insurer; `valid_to` before `valid_from`; duplicate-policy and duplicate-billing races returned 500 instead of 422/409; the idempotency retry path ignored the payment method.

## Phase 7 decisions (made autonomously, easy to reverse)

- **ADR-038 Bed management is a state machine, not a free field.** Only housekeeping transitions are manual; occupied/cleaning changes come from admitting, transferring and discharging. A discharged bed goes to `cleaning` and must be released by staff.
- **ADR-039 Clinical text is for clinicians.** Hospital Administrators (and anyone with `admissions.manage` but not `encounters.manage`) manage beds, boards and rosters but receive `null` for reasons, complaints, triage findings and surgical notes.
- **ADR-040 Emergency care does not wait for identity.** Unknown patients are registered with a description and identified later; admission to a ward needs an identified patient.
- **ADR-041 The surgical safety checklist is enforced, not advisory.** Consent, sign-in and time-out gate the start; sign-out gates completion; phases are immutable. The items are the WHO checklist's headline items; an organization that wants different wording needs a change request.
- **ADR-042 HR is operational, not payroll.** Profiles, licence expiry, rosters, leave and attendance only. Salary, tax and pension are out of scope and would need accountants' input.
- **ADR-043 Facility-scoped HR.** An HR officer assigned to one facility sees and rosters only staff who work there; organization-wide roles see everyone.

## Independent review of Phase 7 (fixed)

- Theatre scheduling checked the surgeon against other surgeons only; a person is now busy if booked in either role, on approved leave, or (for a patient) already in another case. Scheduling locks the theatre, the people and the patient (in a fixed order), so concurrent requests cannot double-book. Only one operation can be live in a theatre. Consent now records who confirmed it and when.
- Hospital Administrators no longer hold `emergency.manage` or `theatre.manage` (triage, surgical consent and the safety checklist are clinical acts); they keep bed management.
- An admission can only link the patient's own encounter at the same facility. Ward rename/create/bed-batch collisions return 422 instead of 500, bed creation is atomic, and a ward with occupied beds cannot be closed.
- Dates beyond the database's range (2038) are refused with 422. A procedure name, laterality and leave type no longer appear in the audit log.
- ED: a patient must be seen (treatment started) before being admitted, discharged or transferred; admitting from the ED also requires the admissions module.
- HR: approving leave and rostering a shift now serialise on the person.
- Left as designed: any active staff member can be named surgeon or attending (there is no per-procedure credentialing), a direct admission does not close an open ED visit for the same patient (closing it as admitted then reports `already_admitted`), and procedure names are visible to everyone who can schedule theatre.

## Phase 8 decisions (made autonomously, easy to reverse)

- **ADR-044 Nigeria only.** States are Nigeria's 36 plus the FCT, requester phones must be Nigerian mobile numbers, prices are NGN, coordinates are bounded to roughly Nigeria. Widening this later is a config and validation change.
- **ADR-045 Facilities list their doctors.** Doctors do not self-register in this phase. The facility records the doctor's consent; the doctor can ask the facility to remove the card. A self-service doctor account is a candidate for a later phase.
- **ADR-046 Platform approval.** The platform decides publication and verification (a human checking licences); there is no automatic verification and the system does not check licence numbers against any register.
- **ADR-047 Booking is a request, unverified.** No OTP or CAPTCHA (needs vendor accounts). Mitigations: per-IP and per-phone limits, honeypot, consent, expiry, and facility staff phoning back before confirming.
- **ADR-048 Public content is duplicated into marketplace tables** instead of reading facility or organization tables, so the public API cannot expose anything the facility did not choose to publish.
- **ADR-049 Retention.** Unanswered requests expire after 14 days; personal details are erased 90 days after a request is closed. Both are config values (`salora.marketplace`). This is a design choice aligned with data minimisation, not a legal determination.

## Independent review of Phase 8 (fixed)

No public data leak was found (every public query is anchored to a listed profile; responses are allow-lists). Fixed:

- The verified badge could outlive the thing it verified: renaming in draft, editing a suspended listing, or changing the phone, website, address or coordinates of a live listing. Now any name/type change removes the badge in every state (and re-reviews a published listing), contact changes remove it while staying live, and submitting always clears it.
- A deactivated facility stayed publicly bookable; the public view now also requires the facility to be active. A suspended listing can no longer confirm requests (declining is always possible).
- Rate limiting: lookups now have their own bucket (10 per minute) so they cannot starve booking; the honeypot returns a convincing success instead of naming the field; per-phone and a new per-facility daily cap are enforced under a lock; client addresses can be taken from a load balancer through `TRUSTED_PROXIES` (unset = trust no proxy). Without that setting every user behind a proxy shares one address, which must be configured at deployment.
- The facility's request list is paged (`before`, `limit`). Personal data: staff decision notes are erased with the rest, and a confirmed appointment in the future keeps its details until 90 days after the appointment. A doctor card can be deleted outright. Websites must be http(s); the insurer filter accepts only plain names; concurrent first-time saves of a listing return 409, not 500.
- Left as designed: with no OTP anyone can type someone else's number into the request form (limits and staff call-backs are the mitigation); a facility reserves its slug when first saved (the platform can reject a squatting name at review); the search `q` is an unindexed LIKE, acceptable at directory scale and rate limited.

## Phase 9 decisions (made autonomously, easy to reverse)

- **ADR-050 Availability is copied, coarse and opt-in.** It is a hint that may be an hour old, never a reservation. No exact quantities (they reveal stock-outs to competitors and invite hoarding) and no prices (price lists need their own governance).
- **ADR-051 Controlled medicines are never advertised.**
- **ADR-052 Telemedicine and ambulance stay contracts.** Both need vendors and a liability/clinical-governance model that only the organization can decide. No placeholder implementation was written, so nothing can claim to work.
- **ADR-053 Lab "booking" is a request naming a service**, not a slot reservation. Real slot booking needs facility-specific capacity rules and is left for when a facility asks for it.

## Independent review of Phase 9 (fixed)

No public leak or isolation hole was found. Fixed: the public "needs a prescription" flag and the medicine name were copied once and could go stale, so the hourly refresh now re-reads the formulary (a safety flag must follow the pharmacy's record); withdrawn, deactivated or controlled medicines are set to `unknown` and vanish from search instead of showing "out"; one failing profile no longer aborts the whole refresh job; a duplicate-listing race returns 422 instead of 500; `GET /public/services` needs a search term of at least 2 characters. Left as designed: the status refresh is hourly (the public page shows `as_of` and tells people to call), and the search is an unindexed LIKE behind the public rate limit.

## Phase 10 decisions (the user answered the design questions)

- **ADR-054 Scope fixed by the user:** vitals/observations, provisional new-patient registration, appointment check-in, read-only working set; 72 hours maximum offline; organization-owned devices; no on-premise server. Defaults chosen by me and recorded in OFFLINE_SYNCHRONIZATION.md: devices approved by someone holding `sync.devices.manage` other than the requester; at most 3 live devices per user; 30-day device tokens; feed retention 5 days; batch limit 50; 5-minute clock tolerance.
- **ADR-055 The sync layer adds no business rules.** Each mutation type calls the existing service with the same permission checks; a device is additionally restricted to its approved facilities. Duplicate patients are never forced (`possible_duplicate` conflict); a closed encounter or an invalid check-in is a conflict for a person to review, not an error to discard.
- **ADR-056 A stale device stays stale until it takes a new snapshot**, so merely calling the API cannot reset the offline clock.

## Independent review of Phase 10 (fixed)

See "Independent review of the server (fixed)" in OFFLINE_SYNCHRONIZATION.md. Key decisions: a transient failure is never recorded as a result (`retry`); only deterministic outcomes are stored; staleness ends only when a snapshot is finished; the feed has a short settling lag; a device sees no more than its user could fetch online.

## Offline client decisions (Flutter)

- **ADR-057 Offline data is erased by a deliberate sign-out, never by an expired login.** An expired login locks the data behind the PIN (a nurse's 8-hour login can lapse mid-shift); a different account or organization erases it; the app warns before any erase that would lose unsent readings.
- **ADR-058 One encrypted file, key in the keystore, PIN as an app gate.** Chosen over an encrypted SQL database to avoid native build dependencies; the data set is small (today's patients for one facility). The PIN is an additional gate, not the encryption key.
- **ADR-059 The offline clock rule uses a high-water mark** so changing the date cannot stretch the 72 hours; the server separately refuses a clock more than 5 minutes off.
- **ADR-060 Offline mode is phone-only.** The web build has no safe place to keep patient data and shows an explanation instead.
- **ADR-061 A patient registered offline exists only as an outbox item until the server accepts it.** No local id stands in for the patient, nothing can be recorded for them, and the MRN is shown only when the server gives it. Chosen over provisional local patient records because every link (visits, readings, check-in) would otherwise need re-pointing at the real id after sync, and a rejected or duplicate registration would leave orphans.
- **ADR-062 Offline registration is never forced.** A lookalike is held for a person to decide online (the server's rule for offline registrations); the phone explains it in plain words.
- **ADR-063 Queues travel to the phone** (snapshot first page and feed) because an offline check-in must name a queue. Only id, facility, name and status are sent.
- **ADR-064 Password reset and invitations use one short one-time code, not a link.** The only client so far is a mobile app, where a long link is awkward; a 10-character code (about 50 bits) with five attempts, expiry and per-address rate limits is not guessable in practice. A link-based flow for a web client can reuse the same service. Invitations and resets share the table and the rules; only the lifetime differs (72 hours, 30 minutes).
- **ADR-065 Setting a password ends every session and does not touch two-step sign-in.** A forgotten password is a reason to distrust existing sessions; a second factor is a separate secret the code must not be able to remove.
- **ADR-066 Sending failures are reported to operators, never to the caller.** Telling the caller the email could not be sent would reveal that the account exists.
- **ADR-067 The witness for a controlled medicine types their own password on the dispensing phone.** This is the server's rule (a colleague's id alone would let a dispenser "witness" themself); the app implements it as a masked box addressed to the witness, sent once on the controlled line only, never stored or logged. The trade-off (a password typed on someone else's phone) is accepted by the existing design; an alternative (a one-time code on the witness's own device) is not built.
- **ADR-068 The demo organization has a stocked dispensary** (three DEMO medicines, one controlled, received through the real stock ledger) so dispensing and its witness rule can be tried without setup.
- **ADR-069 A payment retried after an unknown outcome reuses its idempotency key; anything else gets a new one.** The server refuses a payment without a key and treats the same key as the same payment. The app keeps the key of an attempt whose answer never arrived (lost connection) and reuses it only when the method, amount and reference are identical; a definite refusal or success clears it. This keeps a cashier's retry from charging twice without ever blocking a genuinely different payment.
- **ADR-070 Money in the app is whole kobo, parsed from text with at most two decimals and never through floating point arithmetic,** and shown as naira.
- **ADR-071 The website renders on the server and calls the API from there; the browser never talks to the API.** This keeps the API address private, avoids opening the API to browser origins (no CORS change), makes pages indexable, and lets the site work without JavaScript. The cost is that the API sees the website's address, solved by passing on the visitor address from the trusted end of `X-Forwarded-For` (ADR-072).
- **ADR-072 The visitor address is taken from the end of `X-Forwarded-For`, counting only the proxies the operator says are theirs (`TRUSTED_PROXY_HOPS`); with none, nothing is passed on.** Anything earlier in the list was typed by the visitor and is ignored; a value that is not an address is ignored. Searches are never cached so per-visitor limits stay per visitor.
- **ADR-073 The public site has no cookies, analytics, third-party scripts or fonts.** There is nothing to consent to except the booking request itself, which carries its own consent. The privacy page describes the software's behaviour, names the operator from configuration, and does not claim legal compliance.

### Proposed decisions for private domains, independent hosting and marketplace integration (not yet accepted)

These are written as proposals in `DEPLOYMENT_ARCHITECTURE.md` section 14 and become real decisions only when the owner accepts them.

- **PROPOSED ADR-074 One codebase with roles (`hms`, `central`) and one set of integration contracts for all three deployment models.** Shared SaaS uses the contract through an in-process transport; conformance tests run on every transport.
- **PROPOSED ADR-075 The Host header and any client-supplied tenant identifier are presentation hints, never authority.** Authorization continues to derive from the authenticated membership. A domain routes only after ownership (TXT) and routing (CNAME) are both verified.
- **PROPOSED ADR-076 Outbound-first connectivity.** On-premises and dedicated deployments pull events through an outbound connector by default; push webhooks are optional for reachable hospitals. Both carry the same signed, idempotent, acknowledged events from a transactional outbox.
- **PROPOSED ADR-077 The hospital's scheduler is authoritative.** The marketplace publishes availability hints with an `as_of` time and a booking is real only when the hospital accepts it. A booking never creates a patient record at the hospital.
- **PROPOSED ADR-078 Every provider, wherever hosted, is shown to the public through `provider_public_profiles` and `provider_service_publications`.** Existing `marketplace_*` tables remain the editing surface for shared-SaaS organizations and are projected into the published tables; the public API switches only after identical results are shown.
- **ACCEPTED ADR-079 Certificates: a provider contract with a managed ACME on-demand mode for shared SaaS and a manual mode (monitoring only) for hospitals that manage their own.** Accepted by the owner on 2026-12-13 (an ACME edge with on-demand TLS, not a CDN product, not manual-only). No provider is claimed to work until a staging domain proves it.
- **ACCEPTED ADR-080 Administration screens for hospital and platform administrators live in a new Next.js administration portal (`admin-web`), backed by new admin API endpoints; the mobile staff app shows only a read-only connection status.** Accepted by the owner on 2026-12-13. The portal is built in delivery phase 6; the admin API ships with each phase.
- **ACCEPTED 2026-12-13: start with delivery phase 1 (foundations).** By starting phase 1 the owner has put ADR-074 (roles) and ADR-075 (host is a hint; two proofs before a domain routes) into effect for that phase; the remaining proposed decisions stay proposed until their phases.

### Patient portal decisions (2026-12-25)

- **ADR-081 Patients register themselves; the hospital confirms each booking** (owner's decision). One account works at every hospital, so accounts are global and use a separate guard from staff.
- **ADR-082 An account sees a medical record only after a hospital's front desk connects it with a short-lived code.** Matching by name, phone or date of birth alone would let anyone who knows those details read someone's record.
- **ADR-083 Lab results are shown after a clinician releases each one** (owner's decision). The release belongs to one verification, so a corrected result is hidden until it is released again.
- **ADR-084 Online payments go to each hospital's own subaccount at the payment provider, set only by the platform.** Salora holds no patient money. The hospital refunds; Salora records it.
- **ADR-085 Both phone apps share `frontend/packages/salora_core`** instead of copies of the API client, theme and token storage.
- **ADR-086 (its colours are replaced by ADR-089) One look for the marketplace website and both phone apps** (the admin portal keeps its earlier colours for now; both apps build their screens from `salora_core/lib/parts.dart`, and use the phone's own font): teal `#087F75` and blue `#2455D6` on a light page, Plus Jakarta Sans on the marketplace (copied into the site at build time, so no visitor contacts a font service). Small grey text is darker than the brief's `#64748B` so that it stays readable on the tinted page.
- **ADR-087 The marketplace shows no results map, distance, rating or photo.** The first two would send visitors' searches to a map company, against ADR-073; the others have no data behind them. A listing links to OpenStreetMap for its place and for directions.
- **ADR-088 Saved places live only in the visitor's browser,** so they need no account and Salora does not learn which hospitals someone is interested in. They do not follow a person between devices.
- **ADR-089 One design system for both websites and both phone apps, in the owner's violet palette** (owner's decision, 26 December 2026). Brand `#5B5BEA`, indigo `#2D2C72` and a pale violet page replace the teal and blue, and the administration portal now has the same look. The values live in `tokens.css` (the same file in both sites) and `salora_core/lib/theme.dart`; tests fail if they differ or if words cannot be read. Paler colours from the owner's picture are used for icons only. Rules: [DESIGN_SYSTEM.md](DESIGN_SYSTEM.md).
- **ADR-090 On a computer, hospital staff use the staff app in a browser, not new clinical screens in the administration portal** (owner's decision, 26 December 2026). The clinical screens, permissions and API calls already exist there. It has a menu, a dashboard for each role and wide tables since stage 3. Offline mode stays on phones. Before a hospital uses it in a browser for real work, it needs automatic sign-out for computers left unattended: a sign-in lasts 8 hours today.
- **ADR-091 Stock photos stand for a kind of care, never for a listing, and are served from our own site** (owner's brief, 26 December 2026; narrows ADR-087, which still holds for listings). Each has its source and licence in [DESIGN_ASSETS_AND_ATTRIBUTION.md](DESIGN_ASSETS_AND_ATTRIBUTION.md). Movement uses CSS and the browser's page transitions, with no animation library, and is off for people who ask for less.
- **ADR-092 Demo data is made by the services the real screens use, as the demo staff who would do that work, and never written straight into tables where a service exists.** So numbers, histories, ledgers and audit entries are what a hospital would get, the rules hold (nobody verifies their own result), and a change in the rules shows up in the demo at once. Loading is idempotent within a day and starts a new day on a later one. The hospital is recognised by its accounts and its demo mark together, so a customer whose name starts with DEMO is never touched. A production server never creates a demo from the portal.
- **ADR-093 A dose is recorded against what the nurse saw, and a witness confirms it themselves.** The app sends how many entries the medicine had when the form was opened (`entries_seen`); if there are more now, the server refuses (`409 chart_changed`) and shows them, because the most harmful mistake on a ward is giving the same dose twice. For a controlled medicine the second person types their own password, the same rule as at the pharmacy (ADR-067), because a name chosen from a list proves nothing. Recording is never blocked when nobody else is there: a written reason takes the place of the witness, since a dose that was given and not recorded is worse than one without a witness. The app does not work out when a dose is due: how often is free text, and a wrong "due" is worse than none. That can change once prescriptions have fixed times.
- **ADR-094 One medicine can be stopped by any doctor of the facility, and a stay has a visit to prescribe on.** A prescription could only be cancelled as a whole, by the person who wrote it, and not after something had been given out. On a ward that is the normal situation: the medicine is on the chart, the prescriber is off duty, and one of three medicines has to end now. Stopping therefore belongs to the item, needs a reason, and is open to every prescriber who works there; cancelling and changing the prescription stay with its author. What was given before the stop can still be recorded, because the record must say what happened. Orders need a visit, and the visit that led to the stay is often closed by the time the ward prescribes. Rather than allow a prescription without a visit, the server opens one `inpatient` visit per stay when it is first needed and closes it with the stay. The app never repeats the server's checks: it sends the prescription, shows what a check found, and sends the doctor's reason, so there is one set of rules.
- **ADR-095 An emergency visit has its own visit to write on, and being brought in is a care relationship.** Notes, vital signs, prescriptions and requests hang on a visit of the clinic (`encounters`), and the emergency department had none, so nothing could be written there. As for a stay (ADR-094), the visit is opened with the first thing that needs it, and only when the patient is known, because clinical notes belong to a person. It ends with the emergency visit and cannot be completed or cancelled before, so that the outcome, the bed or the time of death is asked once, in one place. A hospital with several branches found a second gap: whoever treats somebody that was registered at another branch could not read their allergies, because only appointments, queues and visits counted as care. An emergency visit or a stay at the reader's own facility now counts too. The app shows no target waiting time beside a triage colour: the targets differ between triage systems, and a number chosen by a programmer would look like a clinical rule.
- **ADR-096 Planning several shifts answers per day, and what staff see about each other is kept small.** A roster is planned for weeks, and one day that clashes must not stop the others, so `POST /hr/shifts/plan` plans what is possible and returns the rest with its reason; the rules for one shift (no overlap, no approved leave) are asked for each of them, in one place. The roster is never cut silently: when there are more shifts than are sent, the answer says so. Which kind of leave somebody takes can say something about their health, so it is shown to the person and where it is decided, not on the day view or in a notice. The licence number left the list of staff and stands on the page of one person. A shift that clashes with leave approved later is kept and marked instead of being cancelled by itself, because a ward would otherwise lose a nurse without anybody noticing.
- **ADR-097 A report compares with the days before, counts in the hospital's own days, and never judges.** The three reports kept their addresses and got two additions, `previous` and `over_time`, instead of a second set of endpoints for the charts: one question, one audit entry, and the numbers and the chart cannot disagree. Days follow the organization's time zone, because "today" on a report has to be the same day as on the appointment list. The app says "more" and "fewer" and never colours a change as good or bad, since that depends on the number. Every look at a report is audited, so the app keeps an answer while the page is open instead of asking again. The day-by-day numbers are counted in one query per measure, because the reports read the working tables and must stay light. Records that are written once take their time from the application (`StampsCreation`), not from a column default: the database server's clock may stand in another time zone, and a payment must fall on the same day as its bill. The demo's earlier weeks are made by the same services with the clock set back (ADR-092), not by writing rows, so the books of the demo agree like those of a real hospital.
- **ADR-098 An operation is moved, never rewritten, and the server says what comes next.** Consent is given for one operation on one side, so `PATCH /surgical-cases/{id}` changes only time, room and team, and only until the sign-in; anything else is cancelled and planned anew, with a new consent. The step and what a person may do now (`step`, `allowed`) are worked out in one place on the server (`TheatreBook`), so the list, the page and the demo cannot disagree about the order of the safety checks. Every line of a check is confirmed by itself, because one button for all is pressed without reading. The anaesthesia record opens for medicines at the sign-in and not at the first cut, since the anaesthetic comes before it. Medicines are not issued as theatre supplies: they stay with the pharmacy and its controls. The app offers names of medicines and never an amount. Notices about operations name day, time and room, not the patient, because a notice is often read where others can see the screen. Whoever sets up the hospital sees the rooms without seeing who is operated on.
- **ADR-099 The patient app opens on a home page, not on a search form.** The next visit comes first (when and where, never what for: somebody may be looking over a shoulder), then the search, the kinds of care and the verified places. The search is a screen on top of it, with the website's suggestions (`GET public/suggest`). A booking is made in three steps and nothing is sent before the last one, so a mistake is seen before the hospital has it. A visit that began more than four hours ago counts as earlier. The app carries five of the website's licensed pictures (123 KB) so that no phone downloads them again; they show a kind of care and never a listing, a profile or a record. Movement uses Flutter's own animations, asks the phone first whether it wants any, and never touches a person's records.
- **ADR-100 One permanent key signs both phone apps, and only for staging.** The owner makes the key; GitHub has it as a secret and uses it only on a push to `staging`, not on pull requests. `frontend/build-signed-apk.sh` compares the finished app with the key and refuses a debug build, so nothing else can be downloaded. The version number is the number of the run, because it only goes up. A permanently signed debug build would let anyone with the phone and a cable read the app's data, so debug builds never get the key.
