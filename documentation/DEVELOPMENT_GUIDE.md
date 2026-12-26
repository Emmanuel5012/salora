# Development Guide

## Prerequisites

PHP 8.2+ (8.3 recommended) with `pdo_mysql`, `mbstring`, `openssl`, `bcmath`; Composer 2; Docker Desktop (MySQL 8, Redis, Mailpit, MinIO).

## First run

```powershell
cd infrastructure
docker compose -f docker-compose.dev.yml up -d mysql redis mailpit
cd ../backend
composer install
copy .env.example .env      # if .env is missing
php artisan key:generate
php artisan migrate --seed
php artisan salora:create-platform-admin you@example.com "Your Name"   # prompts for a password
php artisan serve
```

Dev database credentials live in `docker-compose.dev.yml` (dev-only defaults, MySQL on host port 3307, Redis on 6380). Production secrets come from the environment and are never committed.

## Tests

```powershell
cd backend
php artisan test                      # SQLite in-memory (fast, default)
```

To run against MySQL (exercises the append-only triggers, real foreign keys and MySQL's identifier limits), create a `salora_test` database and run:

```powershell
$env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3307'; $env:DB_DATABASE='salora_test'; $env:DB_USERNAME='root'; $env:DB_PASSWORD='<dev root password>'
php artisan test
```

Without Docker, a throwaway local server works too: `mysqld --initialize-insecure --datadir=<tmp>` then `mysqld --datadir=<tmp> --port=3308 --skip-log-bin --innodb-flush-log-at-trx-commit=0 --innodb-doublewrite=OFF` (durability off is fine for tests only). Run one test process at a time per database.

## Layout

```
backend/app/Modules/<Module>/{Models,Services,Console,Concerns,Database/Migrations}
backend/app/Http/Controllers/Api/V1      thin controllers
backend/app/Http/Middleware              tenant, platform, module gating, request id
backend/app/Support/Tenancy              TenantContext, TenantScope, BelongsToTenant
backend/config/salora.php                permission catalogue, role templates, auth limits
backend/tests/Feature                    isolation, authz, auth, audit, access grants
```

## Conventions

- New tenant-owned table: `organization_id`, composite unique `(organization_id, id)` if children reference it, model uses `BelongsToTenant` (+ `Auditable`), `organization_id` is **not** fillable.
- New permission: add to `config/salora.php`, add to the relevant role templates, run `RoleTemplateSync::syncForOrganization` for existing organizations (a `salora:sync-roles` command is planned).
- New endpoint: validate, `Gate::authorize(...)`, use scoped queries, return `data` or the `error` envelope. Add tests including a second-tenant attempt.
- Money in integer minor units. Never silently delete or overwrite clinical, financial, stock or audit records.

## Operational commands (Phase 11)

| Command | Purpose |
|---|---|
| `php artisan salora:preflight [--strict]` | Production checklist; exits non-zero on failure. |
| `php artisan salora:seed-demo [--refresh] [--new-password]` | Create the labelled DEMO hospital with work in every department (refuses in production). Prints a one-time generated password. `--refresh` loads a new day of work into the one that is there. The portal's "Load demo data" button does the same. |
| `php artisan audit:verify` | Recompute every audit hash chain. |
| `php artisan marketplace:maintain-requests` / `marketplace:refresh-availability` | Scheduled marketplace upkeep. |
| `php artisan salora:create-platform-admin {email} {name} [--role=]` | First platform operator (prompts for the password). |

## Flutter staff app

`frontend/apps/staff_app` (see its README). Requires Flutter 3.22+ (the installed SDK is 3.22.3 / Dart 3.4.4). `flutter analyze` and `flutter test` run without a device. `/auth/me` now also returns each membership's `permissions` so the app can show only usable screens.


## Flutter patient app

`frontend/apps/patient_app` (see its README). `flutter pub get`, `flutter analyze`, `flutter test`. Code used by both phone apps is in `frontend/packages/salora_core`; after changing it, run the tests of both apps. To try booking locally, run `php artisan salora:seed-demo`: the demo hospital has online booking on and four weeks of free times.

**Online payment locally:** leave `FINANCE_GATEWAY` unset and patients pay at the hospital. To try Paystack, use its **test** key in `PAYSTACK_SECRET_KEY`, `FINANCE_GATEWAY=paystack` and `MARKETPLACE_SITE_URL`, then set the hospital's subaccount code in the admin portal under Marketplace listings.

## Marketplace website

`marketplace-web/` (see its README). `npm install`, `npm run dev`, `npm test`, `npm run typecheck`. Start the API with `php artisan serve` and `php artisan salora:seed-demo` first so there are published listings. `SMOKE_URL=http://localhost:3000 npm run smoke` reads every page of a running site.