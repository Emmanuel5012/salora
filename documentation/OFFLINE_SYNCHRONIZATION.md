# Offline Synchronization (Phase 10)

**Status: the server half and a first client slice are built and tested.** The Flutter staff app (`frontend/apps/staff_app`) now has offline vital-signs entry on top of this protocol: enrolment, an encrypted on-device store, a PIN, the 72-hour rule, snapshot/feed/outbox sync and a conflict-aware outbox screen. It was verified by automated tests with a fake server, by a live end-to-end test against the real API (snapshot, offline reading, send, replay, feed, revoke and erase), and by a web build. **It has never run on a phone or emulator** (the Android build could not be completed on the machine used, because downloads from Google's Android Maven server timed out), so everything in section 6 that depends on the real keystore, the real file system, app lifecycle and biometrics is implemented but unverified on a device. Not built in the client: offline registration and check-in (the server supports them), biometrics (PIN only), screenshot blocking, an administrator screen for device approval.

## Decisions made (answers to section 9)

| Question | Decision |
|---|---|
| Workflows offline first | Vital signs and observations; new-patient registration (provisional); appointment check-in; read-only patient working set. Everything else stays online-only. |
| Maximum offline duration | **72 hours.** Beyond it the server treats the device as stale (feed returns `full_resync_required`; pushed changes become conflicts for review). |
| Device ownership | **Organization-owned** tablets/phones. Personal phones are out of scope until a stricter policy is agreed. |
| On-premise facility server | **No.** Device-level offline only. |
| Who approves devices | Anyone holding `sync.devices.manage` (the Hospital Administrator template), and never the requester. (Default chosen by me; change it if you want a different role.) |
| Retention / legal position of data on devices | Not decided; it is the organization's data-protection call. The working set is minimal by design (section 6). |
| Client | Not started. The server was proven with a scripted client in the tests. |

## As built (server)

- **Enrolment:** `POST /sync/devices` (login token; facilities must be ones the user works at; at most 3 live devices per user) -> `POST /sync/devices/{id}/approve` (`sync.devices.manage`, someone else) -> `POST /sync/devices/{id}/token` (the requester, once approved) returns a Sanctum token whose ONLY ability is `sync`, valid 30 days, replaced (old one deleted) on re-issue. `POST /sync/devices/{id}/revoke` (the owner or a manager) deletes the token: it stops working immediately for everything.
- **Device routes** (token ability `sync`; other API routes answer 403 to it, and a login token answers 403 here): `GET /sync/snapshot` (working set: patients with queue, appointment, admission or open emergency activity at the device's facilities around now, with allergies and recent vitals; returns a `cursor` read before the data, paged by `after`), `GET /sync/changes?cursor=` (the feed after the cursor), `POST /sync/mutations`, `GET /sync/my-conflicts`.
- **Change feed:** `sync_changes` rows are written by model events (patients, allergies, vital signs, queue entries, appointments) inside the same transaction as the change, as allow-listed encrypted snapshots, only for organizations holding the `sync` module. A device receives only the facilities it was approved for AND the user still works at now. Rows older than 5 days are pruned daily (`sync:prune`); a cursor older than the prune point gets `409 full_resync_required`.
- **Mutations** (`vital.record`, `patient.register`, `appointment.check_in`; batches of up to 50, each with a client UUID): executed by the same services and permission checks as the online API, restricted to the device's facilities. Results per mutation: `applied`, `duplicate` (the original result is returned; a retried batch never re-applies), `conflict` (stored in `sync_conflicts` with the device payload and the server state, both encrypted, for a person to review: closed encounter, possible duplicate patient, check-in in an invalid state, device offline too long), `rejected` (invalid, not permitted, outside the device's facilities, unknown type). A device clock more than 5 minutes off is refused for the whole batch.
- **Conflict review:** `GET /sync/conflicts`, `POST /sync/conflicts/{id}/resolve` need `sync.conflicts.resolve` (Doctor, Nurse, Receptionist; not the Hospital Administrator, because payloads can hold clinical content). Resolving records who and a note; it does not re-apply anything: the person re-enters the data through the normal screens.
- Every enrolment step, revocation, batch outcome count and conflict resolution is audited (counts, not content).

## Known limits of this build

No client; no delivery of "revoked, wipe now" except on the device's next contact (a revoked token simply gets 401, and the client must treat 401 and `device_revoked` as a wipe signal); the working set uses a 12-hours-back/24-hours-ahead window for appointments rather than a facility-local calendar day; conflicts are resolved by hand, not automatically; the feed carries no deletions yet (none of the synchronised entities are deleted); no per-device data-volume cap beyond paging.

---

## Design (as approved)

## 1. Goal and non-goals

**Goal:** a nurse, receptionist or clinician at a facility with unreliable internet can keep doing a *small, defined set of low-risk tasks* on a mobile or tablet app when the connection drops, and have the work merged safely when it returns, with no lost and no duplicated records.

**Non-goals (v1):** running the whole hospital offline; offline payments, dispensing, signing or stock changes; peer-to-peer sync between devices; an on-premise facility server; offline use of the public marketplace.

## 2. What may and may not happen offline

Classified by the harm a stale or conflicting write can do.

| Workflow | Offline? | Why |
|---|---|---|
| Patient registration (new patient) | **Yes**, as a *provisional* record | Duplicates are possible; the server runs duplicate detection on arrival and queues possible duplicates for review. The MRN is assigned by the server, so the device shows a temporary local number. |
| Vital signs, nursing observations | **Yes** | Append-only facts; two devices adding readings never conflict. |
| Appointment check-in, queue joining and calling | **Yes** | Idempotent state transitions; conflicts resolved by server rules (below). |
| Reading a limited patient "working set" (today's list, allergies, active alerts, recent vitals) | **Yes**, read only | Needed at the bedside; limited and encrypted (section 6). |
| Drafting a clinical note | **Draft only** | Drafts sync as drafts. **Signing needs a connection** (re-authentication, version check). |
| New appointments, rescheduling | **No** (v1) | Slots are a contended resource; double booking is the main failure. Can be added with a reservation model later. |
| Medication administration (MAR) | **No** (v1) | Double or missed administration is a patient-safety event; needs a design with a clinician review of the conflict rules. |
| Prescribing, ordering lab/imaging | **No** | Allergy and interaction checks must run against current data. |
| Dispensing, stock movements, controlled-drug witnessing | **Never** | Stock is a ledger with atomic decrements; witness confirmation needs live authentication. |
| Billing, payments, refunds, claims | **Never** | Money. The ledger must be written by the server. |
| Break-glass access | **Never** | Needs a live, audited justification. |
| Anything in the platform, HR or marketplace modules | **No** | Not a bedside need. |

The list is deliberately short. Each addition needs its own conflict rule and its own tests.

## 3. Architecture

**Device-local cache, central authority.** The mobile/tablet app keeps an encrypted local database and an outbox of pending mutations. The central Laravel API remains the only authority: it validates every mutation with the same rules and permissions as the online API, so the sync API is a *thin batching and idempotency layer*, never a second implementation of business rules. (A facility-local server is a possible later step; v1 does not need it.)

**Pull (server to device).** A per-organization, per-facility, append-only **change feed** (`sync_changes`: monotonically increasing `seq`, entity type, entity id, operation upsert/delete tombstone, a version number, and the entity snapshot already filtered to what that device may see). The device sends its last `seq` (cursor) and receives the next page. The feed is generated *inside the same transaction* as the change so it cannot miss one. Tombstones are kept for the maximum offline duration plus a margin; a device older than that must do a full re-sync (and its outbox is reviewed, not blindly applied).

**Push (device to server).** The device sends a batch of mutations, each with a **client-generated UUID** (`client_mutation_id`), the entity, the operation, the entity version it was based on, and the client-recorded time. The server processes each mutation independently and returns one result per mutation: `applied`, `duplicate` (already applied; returns the original result), `conflict` (with the server's current version and a reason), or `rejected` (permission, validation, device revoked). The `client_mutation_id` is stored in a unique index (`sync_mutations`), so a retried batch after a dropped connection is harmless. Order within one device is preserved per entity (the device sends dependent mutations in order; the server refuses a mutation whose base version is unknown).

**Time.** Server time is authoritative for ordering. Client time is stored as `recorded_at_client` for clinical meaning (a vital sign taken at 14:05) but is bounded: skew beyond a tolerance, or back-dating beyond the existing limit (7 days for vitals), is rejected. Devices report their clock offset at each contact; large offsets raise a flag on the device.

## 4. Conflict rules per entity

| Entity | Rule |
|---|---|
| Vital signs, nursing observations | Append-only: no conflict. Duplicate detection by `client_mutation_id`. |
| Clinical note draft | One draft per author per note; last write by that author wins; the server keeps drafts' history. A note already signed or amended by someone else is a `conflict` and the offline text is preserved as a new draft, never discarded. |
| Patient (provisional registration) | Server runs duplicate detection; likely duplicates are *not* auto-merged: they enter a review queue. Demographic edits made offline to an existing patient are field-level; identifiers (national id, phone) never auto-overwrite and go to review. |
| Appointment check-in / queue | State machine: a transition applies only if it is valid from the server's current state (checking in an appointment that was cancelled online is a `conflict`, surfaced to the receptionist). |
| Everything else | Not synchronised in v1. |

Every `conflict` is stored (`sync_conflicts`) with both versions, assigned to a role, and visible in a resolution screen; nothing is silently dropped or silently overwritten.

## 5. Devices

- **Enrolment needs an online approval.** A user requests a device; someone with a `sync.devices.approve` permission approves it; the device receives a token carrying a restricted `sync` ability (it cannot call the rest of the API) and is bound to one user, one organization and a set of facilities.
- **Revocation.** An administrator can revoke a device at any time. At next contact the server answers `device_revoked`; the app wipes its local data. A lost device is revoked, and its token and any refresh token stop working immediately for everything else too.
- **Maximum offline duration** (decision: default 72 hours, configurable per organization): after it, the app locks and requires a connection before showing data again.
- **Per-device audit:** enrolment, approval, revocation, each sync session (counts, not content) and each conflict are written to the audit chain.

## 6. Security of data on the device

The server cannot enforce these; the app must, and they are acceptance criteria for the Flutter client:
- Local database encrypted with a key held in the platform keystore (SQLCipher or equivalent); never a hardcoded key.
- Screen-lock / PIN or biometrics to open the app, auto-lock after inactivity.
- The synced **working set is minimal**: only facilities the user is assigned to; only patients with a care relationship today (queue, appointments, admissions, ED) plus those the user searched online in the last 24 hours; a hard cap on patients per device; no billing, insurance, HR or marketplace data; no documents or images.
- Logs and crash reports contain no patient data. No screenshots on sensitive screens where the platform allows.
- Wipe on revoke, on max-offline expiry, on repeated failed unlocks, and on logout.

## 7. Server components (built; see "As built" above)

Module `sync` (already in the module catalogue): tables `sync_devices`, `sync_changes`, `sync_mutations` (unique `client_mutation_id`), `sync_conflicts`; endpoints `POST /sync/devices`, `POST /sync/devices/{id}/approve|revoke`, `GET /sync/changes?cursor=`, `POST /sync/mutations`, `GET /sync/conflicts`, `POST /sync/conflicts/{id}/resolve`; a `sync` token ability; change-feed writers for the in-scope entities only. Each mutation type is a small adapter that calls the existing services (`PatientService`, `VitalSign` recording, queue and appointment services), so no rule is duplicated.

## 8. Test plan (the part that matters)

Written before the code, run on SQLite and MySQL: duplicate batch (same ids twice) applies once; a batch interrupted half-way and retried completes without duplicates; mutations arriving out of order; two devices editing the same patient; a device revoked mid-session; a device offline past the maximum; clock skew and back-dating; a user whose facility assignment is removed while offline (their queued mutations are rejected, not applied); tenant isolation of the change feed (a device never receives another organization's or another facility's changes); a tombstone older than the retention window forcing a full re-sync; permission checks per mutation; the change feed never leaks fields the user cannot see online.

## 9. Decisions (answered, see the table at the top)

1. **Which workflows really must work offline first?** Recommendation: new-patient registration (provisional), vitals and observations, check-in and queue, read-only working set. Everything else waits.
2. **Maximum offline duration** (recommendation 72 h) and **who approves devices**.
3. **Device platforms and ownership** (organization-owned tablets vs personal phones; the second needs a stricter policy).
4. **Do any facilities need an on-premise server** (a whole building offline for days), or is device-level offline enough? The former is a different and much larger project.
5. **Retention and legal position** for data held on devices (a data-protection decision for the organization).
6. **Is there a Flutter team/timeline?** The server half cannot be proven without a client; I would build it together with a minimal client or a scripted client that exercises the protocol.

## 10. Risks

Silent data loss or duplication (mitigated by idempotency keys, no silent overwrites, conflict queue); patient-safety events from stale data (mitigated by the short, low-risk workflow list and by never allowing prescribing, administration or dispensing offline); data exposure from a lost device (mitigated only if the client implements section 6; this must be reviewed in the client, not assumed); clock manipulation (server time is authoritative; client time is bounded); operational complexity (every added workflow multiplies conflict cases, so each is an explicit, reviewed decision).

## Independent review of the server (fixed)

The first commit of the server was reviewed by a separate reviewer; the defects below were fixed in the next commit with regression tests.

- **Lost or mis-recorded mutations.** A unique-key clash or a transient database error (deadlock, timeout) used to be stored as a permanent result, so retrying the same id could never run again, and a unique clash on something other than the mutation id was reported as "duplicate". Now only a hit on the mutation id is a duplicate; transient failures answer `retry` and are NOT recorded; deterministic rejections are recorded and keep their payload (encrypted) so nothing a nurse measured is lost.
- **Conflicts atomic.** The mutation record and its conflict row are written in one transaction; a concurrent retry gets `duplicate`, never a second conflict.
- **Fan-out.** Patient and allergy changes now reach every facility that holds the patient (registered there, or an appointment, queue entry, admission, open emergency visit or open encounter there), not only the registration facility.
- **Feed cursor.** Rows younger than `feed_lag_seconds` (5) are not served yet, so a transaction that commits slightly late is not skipped; the cursor also advances past other facilities' rows, so a quiet facility is not forced into a needless full re-sync. A transaction running longer than the lag could still be missed.
- **Stale devices** stay stale until they read the LAST page of a fresh snapshot (a single call no longer clears it). A **revoked device** is told once to wipe (`403 device_revoked`, then its token is deleted; the client must also wipe on any later 401).
- **Permissions.** A device only receives what its user could read online (vitals need `clinical-notes.view`, allergies `patient-history.view`, encounters/queue/appointments their own permissions); requesting a device needs `patients.view`. Conflict lists hide vital-sign payloads from users without `clinical-notes.view`, and nobody reviews conflicts from their own device.
- **Snapshot** now includes open encounters, today's appointments and queue entries (so a device can discover the ids its mutations need). An offline reading must carry `recorded_at` (it is never defaulted to sync time). The owner can always revoke a lost device; a manager needs access to at least one of its facilities. Check-in locks the appointment so two devices cannot both check it in. Registration through sync is audited.
- **Left as designed or open:** conflicts are resolved by a person re-entering data, with no automatic re-apply; facilities newly granted to a user need a new device approval and snapshot (no backfill); a user can re-collect a device token with a full login (audited, no hardware binding); the working-set window is time-based, not a facility-local calendar day.
## Client as built (Flutter staff app)

- **Storage:** one AES-256-GCM encrypted file (random 32-byte key in the Android Keystore / iOS Keychain via `flutter_secure_storage`); a damaged or key-less file is destroyed, never trusted. The sync token, the PIN hash (PBKDF2-HMAC-SHA256, salted) and the pending-device id are in the keystore, not in the data file.
- **PIN:** 6 digits, weak ones refused, 5 wrong tries erase everything; locks after 2 minutes in the background.
- **Rules enforced on the phone:** data older than 72 hours is not shown until a sync succeeds; signing out, a different account signing in, a server-side removal (`device_revoked` or 401), unreadable data and the Remove button all erase everything. An expired login by itself does not erase unsent readings.
- **Sync order:** push the outbox (batches of 50, each reading keeps one id for ever), then pull the feed; `full_resync_required` reloads the working set but keeps the outbox; conflicts and rejections stay in an Outbox screen with a plain-words reason until a person clears them; `retry` results are sent again with the same id.
- **Readings:** the time measured comes from the phone's clock (the server refuses a clock more than 5 minutes off); the form is shared with the online screen, so limits are identical.
- **Not done:** see the status paragraph above.

### Independent review of the client (fixed)

A separate reviewer read the client; the defects below were fixed with regression tests (`test/offline_regression_test.dart`).

- **Lock, sign-out or erase during a sync.** A sync used to be able to turn "locked" back into "ready" without the PIN, write an empty outbox over a real one, or re-create the erased file. The store now has a generation counter: every lock, load and erase bumps it, a sync captures it when it starts and stops touching anything when it changes, and queued writes from an older generation are dropped.
- **Concurrent saves** could splice the data file (which would then be destroyed as unreadable, taking the outbox with it). Writes are now queued one at a time, each with a snapshot taken when requested. A reading that cannot be stored is removed from memory again, so tapping Save twice cannot create two.
- **Sign-out and switching organization** now warn when readings are unsent (the count is remembered even while the phone is locked); the warning is not shown when nothing is waiting.
- **Erasing releases the phone on the server** (best effort, before the sign-out request) so the 3-device limit is not used up by erased phones.
- **Locked screens** (outbox, vitals) show "locked", never an empty list, and cannot write. An expired login locks the data instead of leaving it open; a different account signing in on the same run erases it at once.
- **72-hour rule:** a high-water mark of the phone clock is kept with the data, so setting the date back counts as expired; expiry is rechecked on resume, every 30 seconds on the offline screen, and before each reading.
- **Working set** is pruned after every sync (open visits, recent queue entries and appointments, patients that still have a reason to be there, five readings per patient); readings marked entered-in-error are removed.
- **PIN:** the try is counted before the slow comparison and checks are serialised; a damaged counter counts as used up.
- **Sync results:** `retry` items are reported, keep their id, and go to the back of the line; server answers the app cannot read are reported instead of crashing, and one bad feed row cannot stop the cursor.
- **Offline vitals screen** repeats the patient's MRN, date of birth and sex on the form, says which open visit a reading goes to, and lists every saved reading for the patient (with notes).
- **Android:** cloud backup and device-to-device transfer are switched off for the app, and screenshots / the recent-apps thumbnail are blocked (`FLAG_SECURE`); both are written but not yet run on a device. The PIN hash runs 120,000 PBKDF2 rounds in pure Dart on the UI thread; whether that stalls slow phones is unmeasured.
- **Device approval screen (built after the review):** administrators with `sync.devices.manage` approve, decline or remove phones from a Phones screen instead of the API. Removal needs a reason (at least 5 characters) and warns that unsent readings on the phone are lost. A live check against the real API caught a wrong field name (`revoke_reason`) copied into the fake-server tests, which would have left the reason blank for removed phones.
- **Left as designed or open:** a removal by the server erases unsent readings too (the stated design: an untrusted device keeps nothing); biometrics are not offered.

### Offline registration and check-in (client)

- **Server addition:** queues of the device's facilities now travel in the snapshot (first page only) and the change feed as type `queue` (`id`, `facility_id`, `name`, `status`), visible to anyone who may read queue entries. A check-in must name a queue, and a phone could not otherwise learn queue ids. A live test found that the feed payload for a queue created a moment earlier carried no `status` (the database default is not on the in-memory model), so phones dropped it as "not open"; the payload now reads the status from the row.
- **New patient:** the form is checked on the phone (names, date of birth year-month-day and not in the future or before 1900, sex), saved in the outbox as `patient.register` with the facility the phone was approved for, and listed as "waiting to be registered, no MRN yet". It is never added to the patient list as if it existed, and nothing can be recorded for it until the server accepts it. The same person (name and birthday) cannot be queued twice. The MRN is given by the server; the person sees it under "Done (last 24 hours)" after the sync. A registration that looks like an existing patient is never forced: it stays in the outbox as needing attention, with an explanation, for a colleague to check online.
- **Check-in:** only appointments with status `confirmed` can be checked in, with a queue at the appointment's facility and a priority (normal, urgent, emergency). One pending check-in per appointment. The queue ticket appears under "Done" after the sync. If the appointment was cancelled or already checked in elsewhere, the server's answer is shown in plain words and nothing is lost silently.
- **Facility of the phone:** remembered at approval. Phones approved before this was remembered work it out from their queues, visits and appointments when those all point to one facility, and otherwise ask for one sync first.
- **Who sees it:** the Offline tile is offered to people who may view patients and who can record vital signs, register patients, or manage queues (front-desk staff were previously excluded). The patient list only opens the vitals screen for people who can record vital signs. The server still enforces every permission.
- **Kept for a day:** the answers (MRN, ticket) are stored with the working set in the encrypted file for 24 hours and survive a fresh snapshot.