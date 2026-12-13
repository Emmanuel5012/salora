# Testing Strategy

## What exists

All tests are PHPUnit feature tests in `backend/tests/Feature` (HTTP level, real database, real migrations and triggers). Run `php artisan test` (SQLite in memory, about 4 minutes) and the same suite against MySQL 8:

```
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=salora_test DB_USERNAME=root DB_PASSWORD= php artisan test
```

Every phase was committed only when the full suite passed on **both** SQLite and MySQL 8.0.42. MySQL catches what SQLite cannot: identifier length limits, foreign-key parent index rules, trigger behaviour, JSON queries.

Run only one test process per database at a time, and do not edit code during a run.

## Layers and what each is responsible for

1. **Tenant isolation** (every module): another organization gets `404` or an empty list on read, `404`/`422` on write, never a cross-tenant link; database-level composite foreign keys are tested directly.
2. **Authorization**: each permission boundary has a positive and a negative test (the wrong role gets `403`); separation of duties (self-approval refused) is tested wherever it exists; facility restriction is tested with a second facility.
3. **Business invariants**: stock never negative, a bed has one patient, a surgery cannot start without the checklist, a retried payment is one receipt, the ledger always balances and reconciles, a claim cannot exceed its cover, append-only tables reject UPDATE/DELETE.
4. **Concurrency backstops**: the real defence is a unique index, conditional UPDATE or row lock; tests assert the outcome those produce (for example a failed admission leaves the bed free). True parallel races are *not* simulated; see gaps.
5. **Privacy**: encrypted columns are checked raw in the database; audit entries are checked for PHI; the public marketplace has tests that scan every response for internal ids and patient data and assert the exact key set of each response.
6. **Abuse**: rate limits, caps, honeypot, signature checks.

## Independent review

After each phase a separate reviewer (a fresh agent given only the code and the design intent, told to look for real defects) read the new code. Findings were fixed with regression tests before the phase was committed; the lists are in DECISIONS.md. This is a useful extra pair of eyes, not a substitute for a human security review.

## Known gaps (not tested)

- **Real parallelism**: no test runs two requests at the same instant. Row locks and unique indexes are relied upon and reviewed by reading.
- **Load and soak testing**, MySQL failover, and multi-node behaviour have not been done.
- **No browser or mobile UI tests** because no UI exists yet.
- **Scheduler and cron wiring** are tested by calling the commands, not through `schedule:run`.
- **Payment provider and insurer integrations** are tested only through a signed-callback reference gateway; nothing talks to a real provider.
- **Penetration testing** by a third party has not been done.
- **Backup/restore** is documented, not exercised by automated tests.

## Adding tests

Use `Tests\Support\MakesTenants` (`makeOrg`, `member`, `makeFacility`, `makePatient`, `actingAsMember`). Remember: `$this->as($user)` mutates the test client, so compute any ids you need from other users *before* the call that sets the actor. Public-marketplace tests switch the throttle middleware off; `MarketplaceThrottleTest` covers the limiters. Never hardcode credentials in a test that exercises generated ones.


## Deployment and integration (proposed test plan)

Status: **phases 1 to 5 are built and passing (phase 5 only in part, see below); everything else is a plan.** Phase 5 (`ConnectorHarnessTest.php`, rows C1, C2 and part of E1): two real PHP processes, a hub (`php -S`) and a hospital connector with its own database, cache and storage and no server, talking over real HTTP on one machine. It proves: publish and approval through the connector, request, decision and visitor status end to end; three requests queued while the connector is stopped arrive in order and once; a connector killed after sending a decision and before acknowledging does not send a second decision on recovery; the connector survives the hub being down and recovers; wrong credentials fail clearly and change nothing. It does **not** prove: TLS, a real network or firewall, a real hospital scheduler, running as a service, load, or the whole conformance suite on a dedicated instance (E1 stays open). Run only on Windows so far. Phase 4 (`BookingSyncTest.php`, ids B1 to B6): encrypted storage and same-transaction event, minimal event content, no patient created, personal details absent from logs, unknown or foreign services refused, caps and honeypot, accept/reject/propose and what the visitor sees, one decision only, idempotent retries, strict fields, status changes, isolation between connections, scopes, visitor cancel, expiry, retention purge, offline catch-up in order, the whole flow over push, append-only history. Phase 3 tests (`PublicationTest.php`, ids P1 to P6): submission and review, versions (applied, unchanged, stale), identity changes returning a profile to review, withdrawal, slug collisions, unknown and forbidden fields refused, doctor consent, batches, availability hints (freshness, no counts), tenancy between connections, and the public API (merged search with identical response shape, no internal identifiers, suspended or offline connections). Phase 2 tests are `GatewayAuthTest.php` (client credentials, `private_key_jwt`, mutual TLS, scopes, token lifetime, immediate suspension, tenancy, idempotency, validation, size, HTTPS, rate limits, rotation, audit) and `GatewayEventsTest.php` (signing and replay window, outbox, inbox, pull and acknowledgement, checkpoint and reconnection, push with signature, backoff, dead-letter and retry, in-process, a conformance check that all three transports deliver the same envelope, heartbeat status, admin API). Push delivery is tested against a faked HTTP client, not a real receiver; there is **no separate-process connector test yet** (rows C1, E1 stay open), no load test, and the append-only guarantee of events is enforced in the model, not by a database trigger. Phase 1 tests are `tests/Feature/DomainTest.php`, `CertificateCheckerTest.php` and `DeploymentRolesTest.php`; they use a fake DNS resolver and, for the certificate monitor, a real local TLS server with generated certificates. Their test names carry the id of the row they exercise (the numbering below was refined while writing them; the names in the test files are the record). X4 (composite foreign key) runs only on MySQL and is skipped on the SQLite test database: **not yet run against MySQL**. D10 (real DNS and real certificate issuance) has **not been run**. The rest below: none of these tests exist yet. Each row says what will be exercised and how; a capability is described as working only after its row has run and passed (the rule in `DEPLOYMENT_ARCHITECTURE.md`, principle 8). Items that need a public domain, the public internet or real vendors are marked **staging only** and stay "not verified" until run there.

**Harness.** The existing PHPUnit suite covers a single instance. Cross-instance behaviour needs a harness that starts two or three real application processes (each with its own database file), for example a central instance, a dedicated hospital instance and a separate on-premises instance, and drives them over HTTP: `tests/integration/` with a runner script that starts and stops them, seeds each, and can cut a connection (stop a process, or block the connector's outbound address) to simulate an outage. In-process tests use fakes for DNS, the certificate provider and the clock.

| Id | Scenario | How |
|---|---|---|
| D1 | Two hospitals on different custom domains each resolve to their own organization and branding | Feature test, fake resolver |
| D2 | Several organizations on shared infrastructure never see each other's data through any domain | Feature test: every tenant route via every domain with the other tenant's user |
| D3 | A domain with only the TXT proof cannot become active or route | Feature test |
| D4 | A domain with only the routing proof cannot become active | Feature test |
| D5 | Both proofs plus a valid certificate check make it active; each transition is audited | Feature test |
| D6 | Unknown, unverified, suspended and removed hosts return 404 before any tenant code runs | Feature test |
| D7 | Certificate monitor: valid, expiring (30, 14, 7 days), expired, name mismatch, unreachable | Against a local TLS server with generated certificates |
| D8 | The edge's "may I issue?" endpoint answers yes only for eligible domains and only with the shared secret | Feature test |
| D9 | Hostname normalization, uniqueness, conflict between organizations, cooling-off release, IPs and wildcards refused | Feature and unit tests |
| D10 | Real DNS verification and real certificate issuance | **Staging only** |
| X1 | A client-supplied organization id in a header, query or body never grants access | Feature test |
| X2 | A user of organization B signing in through organization A's domain gets no access to A | Feature test |
| X3 | A token for connection A cannot read or write connection B's events, publications, bookings or checkpoints | Feature test with two connections in two organizations |
| X4 | New tables are tenant-scoped and fail closed without a context; composite foreign keys hold at the database level | Extends `TenantIsolationTest` |
| G1 | Client credentials: unknown client, wrong secret, retired credential, suspended connection, scope subset | Feature test |
| G2 | `private_key_jwt`, and mutual-TLS fingerprint accepted only from a trusted proxy | Feature test |
| G3 | Signed webhooks: bad signature, old timestamp, replayed event id | Feature test |
| G4 | Idempotency: same key and body replays, different body conflicts | Feature test |
| G5 | Rate limits per connection with `Retry-After` | Feature test |
| G6 | Credential rotation with overlap; retired credential refused at the next request | Feature test and harness |
| P1 | Public API responses contain only allow-listed keys and no internal ids (extends the existing key-set tests) | Feature test |
| P2 | A doctor without recorded consent, a licence number, and a patient field are refused or dropped; nothing unauthorized is stored | Feature test |
| P3 | Publication versions: a lower version is `stale`, reordering is safe | Feature test |
| P4 | The public API returns identical results before and after the switch to the published tables | Comparison test on seeded data |
| B1 | The full booking flow succeeds over each transport (in process, webhook, pull connector) | Conformance suite on the harness |
| B2 | A request for a slot that the authoritative scheduler no longer has is rejected even though the hint said open | Harness |
| B3 | Rejection and proposed-time outcomes reach the visitor's status | Feature test and harness |
| B4 | Duplicate delivery of one event creates one booking | Feature test and harness |
| B5 | A decision sent twice with the same key is applied once; with a different body, refused | Feature test |
| B6 | Expiry: undelivered or undecided requests expire visibly and the hospital is told | Feature test with a fake clock |
| B7 | A visitor cancellation reaches the hospital and releases the booking | Harness |
| B8 | The status history is complete, ordered and append-only (a trigger blocks edits) | Feature test |
| B9 | The request event carries exactly the allowed key set (no clinical or identity data) | Feature test |
| R1 | Hospital offline: events wait or retry; the public sees "not taking online requests" after 15 minutes | Harness and fake clock |
| R2 | After 24 hours or the request expiry an undelivered event is dead-lettered into an integration conflict | Feature test with a fake clock |
| R3 | Disconnection then reconnection: the connector resumes from its checkpoint and no event is lost or applied twice | Harness |
| R4 | Events pruned during a long outage: full re-publication reconciles and records any difference | Harness |
| R5 | Clock skew between hospital and hub is detected | Feature test |
| C1 | The outbound connector fetches and completes a booking from a separate instance with no inbound access to it | Harness: the hospital process listens on no port reachable from the hub |
| C2 | The connector survives the hub restarting and the hub's token endpoint being briefly unavailable | Harness |
| E1 | A dedicated hospital instance with its own database passes the whole conformance suite | Harness |
| E2 | Tenant export from one instance and import into another preserves rows and relationships | Harness, once the export exists |

**Reporting.** A run produces a table of these ids with pass, fail or not run. Documentation and status messages may say "verified" only for ids that passed in that run.