# Moving a hospital between deployment models

**Status: the export and import commands are built and tested (SQLite to SQLite, in one test process). This runbook as a whole has never been carried out on real infrastructure, and a MySQL to MySQL move has not been run. Do a rehearsal on copies before any real move.**

Models: shared cloud (`shared_saas`), dedicated cloud (`dedicated_cloud`), on-premises (`on_premises`). The package must allow the target model (`GET /organization/entitlements`; the platform operator can grant it).

## What travels and what does not

| Travels (verified by row count and checksum per table) | Does not travel, and why |
|---|---|
| The organization row, member accounts (name, email, phone, status), every organization table (patients, clinical, laboratory, pharmacy, stock, finance, audit log...), attachments (patient documents, imaging files) | **Passwords, MFA secrets, sessions and tokens**: members set a new password on the new deployment (the forgot-password flow). |
| Role *names* per member | **Roles themselves**: rebuilt from the role templates of the target release, then assigned again by name. A custom role that is not a template is reported and not assigned. |
| | **Domains**: must be proved again at the new address. **Connections and published profiles**: belong to the hub; create a new connection for the new deployment. **Device sync state**: devices enrol again. **Support access grants**: time-limited. **Subscription and modules**: follow the package chosen on the target (`--plan`). **Shared-cloud marketplace listings and visitor booking requests**: hub data. |

## Preconditions

1. Target deployment is **empty for this organization**, has run the **same release** (the importer compares the last migration and refuses a different one), and has run the seeders.
2. **The same `APP_KEY` on both sides.** Patient details and lookup indexes are encrypted with it; with a different key they are unreadable. The importer refuses a different key unless `--allow-different-key` is given (do not).
3. A freeze window agreed with the hospital, and a backup of the source taken and a restore of it tested (`DEPLOYMENT_GUIDE.md`).
4. The export directory is **not encrypted** and contains patient data: put it on an encrypted disk, transfer it over a secure channel, delete it afterwards.

## Steps

1. **Freeze.** Platform operator suspends the organization (`PATCH /platform/organizations/{id}/status`) so staff cannot write. Note the time.
2. **Final export** on the source:
   `php artisan tenant:export <organization-id> /secure/export-<date>` (exit code 2 means some attachments were missing on the source; read the list and decide).
3. **Copy** the directory to the target host. Keep the source untouched.
4. **Check without loading** on the target: `php artisan tenant:import /secure/export-<date> --dry-run` (verifies key, release, every file checksum, attachments, account clashes).
5. **Load:** `php artisan tenant:import /secure/export-<date> [--plan=professional]`. It loads in one transaction, compares counts and checksums for every table and checks links between imported rows before committing, then rebuilds roles, subscription and modules, restores attachments, and verifies the audit chain. Any failure before the commit leaves the target unchanged.
6. **Reconnect:** assign the deployment instance (`PUT /platform/organizations/{id}/deployment`), register and verify the domains (`/hospital/deployment` in the admin portal), create a new platform connection and give the hospital its secret (`/platform/connections`), start the connector (`connector:run`) if the hospital is externally hosted.
7. **Check by people:** the hospital administrator signs in (after setting a password), opens a few known patients and the latest day's work, and confirms the counts the importer printed against what they expect. Run `php artisan audit:verify --chain=<organization-id>` and `php artisan salora:preflight`.
8. **Switch** traffic (DNS) when satisfied. Keep the source frozen and intact for the agreed period (suggest 30 days).
9. **Close out:** delete the export directory; decommission the source only after the hospital signs off.

## Rollback

Before step 8 nothing has changed for users: unfreeze the source (`status` back to active) and discard the target. After step 8, new work exists only on the target; going back needs a new export from the target and the same procedure in reverse.

## Known limits

- Import loads an organization into a deployment that does not already know it; it does not merge, and does not update.
- Member accounts are matched by id and email: if any exist on the target the import stops. Use a fresh target.
- References from organization rows to accounts that are not members (for example platform staff who acted on the data) are kept as they are and reported as warnings; they point at no account on the target.
- Checksums compare numeric spellings loosely so SQLite and MySQL agree; whether a real MySQL to MySQL (or SQLite to MySQL) move round-trips every column type has not been tested.
- Large organizations: export streams rows, import loads in chunks of 200 inside one transaction; no size or time has been measured.
