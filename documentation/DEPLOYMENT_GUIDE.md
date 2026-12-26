# Deployment Guide

Status: **written from the code and the development environment; a production deployment has not been performed or load-tested.** Treat this as a checklist to execute and verify, not as a record of a working production system. A backend `Dockerfile` exists for staging on Azure (see `AZURE_STAGING.md`; the image is built in CI, not yet run on a host); the development services are in `infrastructure/docker-compose.dev.yml`.

## 1. Requirements

PHP 8.2+ with `mbstring`, `openssl`, `pdo_mysql`, `bcmath`, `intl`, `fileinfo`; Composer 2; MySQL 8.0 (utf8mb4; triggers are used, so the application user needs `TRIGGER` privilege during migration, and `log_bin_trust_function_creators=1` if binary logging is on); Redis (cache, rate limits, queues) recommended; an S3-compatible object store for uploads (the code currently stores files on the configured Laravel disk); a reverse proxy (Nginx or similar) terminating TLS; a process manager for queue workers and the scheduler.

## 2. Configuration

Copy `.env.example` to the secret store of your platform and set at least:

| Variable | Notes |
|---|---|
| `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...` | |
| `APP_KEY` | `php artisan key:generate --show`. **Back it up separately.** Losing it loses all encrypted data. |
| `DB_*` | MySQL 8; a dedicated user. |
| `CACHE_STORE`, `QUEUE_CONNECTION`, `SESSION_DRIVER` | Use `redis` (or `database`) in production. Never `array`/`sync`. |
| `SALORA_DEPLOYMENT_MODEL`, `SALORA_DEPLOYMENT_INSTANCE`, `SALORA_ROLES` | `shared_saas` (default), `dedicated_cloud` or `on_premises`; roles `hms`, `central` or both (default both). A hospital-owned deployment sets `hms` only: it then has no marketplace or edge routes. A misspelt role grants nothing. |
| `SALORA_PLATFORM_HOSTS`, `SALORA_ENFORCE_HOSTS` | Comma-separated hostnames this deployment itself serves (`*.example.com` allowed). With enforcement on, any other Host must be an active customer domain or the request is a 404. Turn enforcement on only after listing every platform hostname (API, website, health checks), or those will be refused. |
| `CONNECTOR_CENTRAL_URL`, `CONNECTOR_CLIENT_ID`, `CONNECTOR_CLIENT_SECRET` | **Hospital deployment only.** Where the hub's integration API is (https), and the credentials the platform issued for this hospital's connection. Run `php artisan migrate`, then keep `php artisan connector:run` running under a process supervisor (it loops, sleeping `--sleep` seconds between passes) and publish with `connector:publish profile.json`. The hospital needs no inbound port or public address. `CONNECTOR_HANDLER` names the class that consults the hospital's scheduler; the default only stores requests for staff (`connector:decide`). `CONNECTOR_ALLOW_INSECURE_HTTP` exists for local tests only. |
| `MARKETPLACE_BOOKING_RATE_PER_HOUR`, `MARKETPLACE_BOOKING_RATE_PER_MINUTE` | Public booking submissions allowed per visitor address (defaults 5 and 2). Leave as is outside tests. |
| `INTEGRATION_REQUIRE_HTTPS`, `INTEGRATION_MTLS_PROXIES`, `INTEGRATION_RATE_LIMIT` | The integration API refuses plain HTTP when `INTEGRATION_REQUIRE_HTTPS` is true (default in production). `INTEGRATION_MTLS_PROXIES` lists the proxy addresses allowed to report a client-certificate fingerprint (empty: never trusted). Rate limit is per connection per minute (default 300). The Laravel scheduler (`php artisan schedule:run` every minute) must be running: it delivers events and applies the heartbeat rule. |
| `SALORA_EDGE_HOSTNAME`, `SALORA_EDGE_ADDRESSES` | What customers point their domain at (a CNAME target, or addresses for a bare domain). Shown to them in the DNS instructions. |
| `EDGE_SHARED_SECRET` | Long random value shared with the TLS edge, which sends it as `X-Edge-Secret` when it asks `GET /api/internal/domains/allowed?domain=` whether it may obtain a certificate. Unset means the endpoint refuses everything (503). Also make the endpoint reachable only from the edge. |
| `TRUSTED_PROXIES` | IP/CIDR list of your load balancer(s). Without it every user shares one address for rate limiting. |
| `CORS_ALLOWED_ORIGINS` | Comma-separated web origins (admin app, marketplace site). |
| `FINANCE_GATEWAY`, `FINANCE_WEBHOOK_SECRET` | Leave empty unless a payment gateway adapter exists and has been verified. |
| `MAIL_*` | Needed for password reset and invitations (the only emails the system sends). Configure a real provider (`MAIL_MAILER=smtp` or another Laravel mailer, `MAIL_FROM_ADDRESS`). With `MAIL_MAILER=log` (the default in `.env.example`) the message, including the one-time code, is written to the application log: development only. No provider has been tested here. |

## 3. First deploy

```
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --class=DatabaseSeeder --force     # reference data only: modules and plans (idempotent)
php artisan config:cache && php artisan route:cache
php artisan salora:preflight --strict                  # must pass
php artisan salora:create-platform-admin you@example.com "Your Name"   # first platform operator (prompts for the password; do not script it)
```

Create customer organizations through the platform API (`POST /api/v1/platform/organizations`). `salora:seed-demo` creates a clearly labelled DEMO organization for evaluation; it refuses to run in production without `--allow-production`, and a demo tenant must not hold real patients. Once a demo is there, "Load demo data" on the portal's Organizations page (or `salora:seed-demo --refresh`) gives it a new day of work.

## 4. Scheduler and workers

Run the scheduler every minute (`* * * * * php artisan schedule:run`). It runs `patient-bookings:expire` (every 5 minutes: gives back unpaid times), `patient-bookings:find-late-payments` (hourly), `marketplace:maintain-requests` (daily 02:30: expiry and erasure of personal data) and `marketplace:refresh-availability` (hourly). Also schedule `audit:verify` (daily) and alert on a non-zero exit. No queued jobs exist yet; a worker is not required today.

## 5. Web server

Point the document root at `backend/public`, deny access to everything else, force HTTPS, set a body size limit (uploads are capped in the application too), and pass the real client address in `X-Forwarded-For` from a proxy listed in `TRUSTED_PROXIES`. Use `GET /api/v1/health` (liveness) and `GET /api/v1/health/ready` (database and cache) for monitors.

## 6. Backups and restore

- MySQL: daily full backup plus binary-log shipping (point-in-time recovery), encrypted, stored off the database host, retention per your policy.
- `APP_KEY` and uploaded files are part of the backup set; a database restored without the key is unreadable where encrypted.
- **Restore drill before launch:** restore into an empty database, run `php artisan migrate --force` (should be a no-op), `php artisan audit:verify` (chains intact) and `GET /finance/reconcile` as an organization-wide user (ledger agrees with invoices and claims). A backup that has not been restored is not a backup.

## 7. Upgrades and rollback

Deploy to a maintenance window: `php artisan down`, back up, deploy code, `migrate --force`, `salora:preflight`, `php artisan up`. Migrations are forward-only in practice (several create triggers and composite constraints); the rollback plan is restore-from-backup plus the previous release.

## 8. Not yet verified

Multi-node behaviour (cache and locks assume a shared Redis), load and soak testing, failover of MySQL, object-store uploads, log shipping, and the CI workflow in `.github/workflows/ci.yml` (written, never run on a hosted runner because the repository has no remote).


## 9. The public website (`marketplace-web`)

Not yet deployed anywhere. To deploy: Node 20+, `npm ci && npm run build && npm start` behind a reverse proxy with HTTPS.

| Setting | Meaning |
|---|---|
| `API_BASE_URL` | The Salora API address, for example `https://api.example.ng/api/v1`. Required in production. Server-side only. |
| `SITE_URL` | The public address of the website (links, sitemap, canonical addresses). |
| `OPERATOR_NAME`, `OPERATOR_CONTACT_EMAIL` | Who runs the marketplace; shown on the privacy page. Set before going live. |
| `TRUSTED_PROXY_HOPS` | How many reverse proxies in front of the website append to `X-Forwarded-For` (0 to 5). `1` for one proxy such as nginx. |

**Rate limits depend on this being right.** In the API's environment set `TRUSTED_PROXIES` to the address of the website server (so the API reads the visitor address the website forwards). The reverse proxy in front of the website must overwrite, not trust, any `X-Forwarded-For` a visitor sends. If either is missing, every visitor shares one rate-limit allowance and booking requests will be refused after a handful per hour across the whole country. Check this with a test from two different networks before opening the site.

The website stores nothing. Requests it makes to the API carry the phone number only in a POST body. Do not log request bodies at the proxy. Keep `MAIL_*` unrelated: the website sends no email.

## 9b. After upgrading to the packages release

Re-run `php artisan db:seed --force` (it is idempotent) so plans get their names and entitlements. Organizations created before this release keep their subscriptions and are then covered by the shipped package values; until the seeder has run they are treated as the most restricted package.

## 9c. After upgrading to the patient-death release

Re-run `php artisan db:seed --force` so the new permission `patients.reverse_death` exists and is given to the Organization Owner, Hospital Administrator and Medical Director templates, then run the migrations. Until the seeder runs nobody can reverse a death record. Recording a death through a discharge, an emergency-visit close or an encounter now needs a doctor and a time of death: tell nursing staff, who could previously close these as `deceased` without a record.

## 9d. Messaging

The scheduler must run (`php artisan schedule:work` or the cron entry): `messages:dispatch` delivers queued email and SMS every minute and `admissions:accrue-bed-days` records bed-day charges daily. Email uses Laravel's mailer: set `MAIL_MAILER`, `MAIL_HOST` and so on, and `MESSAGING_EMAIL_DRIVER=mail`. SMS needs a gateway that accepts a JSON POST `{to, message}` with a bearer token: set `MESSAGING_SMS_DRIVER=http`, `SMS_GATEWAY_URL`, `SMS_GATEWAY_TOKEN`; if your provider's API differs, a small driver is needed. With `log` drivers messages are only written to the application log and shown as `logged` in the outbox. Re-run `php artisan db:seed --force` so the `messaging.manage` permission exists.

## 10. The administration portal (`admin-web`)

Node 20+, `npm ci && npm run build && npm start` (port 3100) behind a reverse proxy with HTTPS. Never expose it on plain http: the sign-in cookie is marked Secure in production.

| Setting | Meaning |
|---|---|
| `API_BASE_URL` | The Salora API address including `/api/v1`. Required in production. Server-side only. |
| `ADMIN_INSECURE_COOKIES` | `1` only to run the production build over plain http on a developer machine. Never in production. |

The portal calls the API from its own server, so the API's `CORS_ALLOWED_ORIGINS` does not need to list it. Not yet deployed anywhere. Put it on an address that is not linked from the public site and restrict it by network where possible.

## 9e. Upgrade steps for the records, packages and billing releases

1. Run `php artisan migrate` (migrations 2026_02_16 to 2026_02_25).
2. Re-run the seeder (`php artisan db:seed --class=DatabaseSeeder`) so new permissions (`mortuary.manage`, `patients.reverse_death`, `messaging.manage`) reach existing roles and the plans receive `max_facilities` / `max_users`.
3. Check each organization is within its package: `GET /organization/entitlements` shows usage. Organizations above their limit keep working but cannot add facilities or people until upgraded or given an override.
4. Set plan prices (`PATCH /platform/plans/{code}`). `platform:bill-subscriptions` runs daily from the scheduler; it only invoices active subscriptions and free plans are never invoiced.
5. Messaging: leave `MESSAGING_DRIVER=log` until an SMS/email provider is configured and tested; with `log` nothing is delivered (rows show `logged`).
6. Encrypted exports: `TENANT_EXPORT_PASSPHRASE='…' php artisan tenant:export {org} {dir} --encrypt`; keep the passphrase apart from the files. Import: the same variable and `tenant:import {dir}`.
7. Staff app: `flutter pub get`; Android needs the USE_BIOMETRIC permission and an AppCompat theme (both added); iOS needs `NSFaceIDUsageDescription` (added). Generated localisation files are in `lib/l10n`; regenerate with `flutter gen-l10n` after editing the ARB files.
