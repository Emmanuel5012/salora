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
