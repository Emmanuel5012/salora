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

To run against MySQL (exercises the audit-table triggers and real foreign keys), create a `salora_test` database and run with `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3307`, `DB_DATABASE=salora_test`.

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
