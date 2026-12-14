# Staging on Railway

Status: **written, not yet executed.** The Dockerfile has not been built or run (Docker was not running on the machine where it was written), so the first Railway build is its first test. Staging only; do not point production at this setup without a review.

## What you do (accounts and secrets are yours)
1. Create a Railway account and a project named e.g. `salora-staging`.
2. Add a **MySQL** service to the project (Railway's MySQL plugin).
3. Add a service from the GitHub repo `Emmanuel5012/salora`, branch `staging`. In its settings set **Root Directory** to `backend` (the `Dockerfile` and `railway.json` are there).
4. In that service's **Variables**, set (use Railway's variable references for the database values):

| Variable | Value |
|---|---|
| `APP_ENV` | `production` (staging behaves like production on purpose) |
| `APP_DEBUG` | `false` |
| `APP_KEY` | output of `php artisan key:generate --show` (run locally; keep a copy in your password manager) |
| `APP_URL` | the service's public `https://...up.railway.app` address (Settings > Networking > Generate Domain) |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | `${{MySQL.MYSQLHOST}}`, `${{MySQL.MYSQLPORT}}`, `${{MySQL.MYSQLDATABASE}}`, `${{MySQL.MYSQLUSER}}`, `${{MySQL.MYSQLPASSWORD}}` (rename `MySQL` if your service has another name) |
| `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` | `database` (tables come from the migrations; no Redis needed for staging) |
| `TRUSTED_PROXIES` | `*` (Railway terminates TLS in front of the container) |
| `LOG_CHANNEL` | `stderr` |
| `MAIL_MAILER` | leave `log` until a provider is chosen (messages are not delivered) |

Never commit these values or paste them into chat.

## What happens on deploy
The container runs `migrate --force` and the reference-data seeder on every start, caches config and routes, runs the scheduler (`schedule:run` every minute) beside Apache, and refuses to start if `APP_KEY` is missing. Railway checks `GET /api/v1/health`.

Triggers are created by the migrations, so the MySQL user needs the `TRIGGER` privilege. Railway's default MySQL user is the owner, which has it. If migration fails with a privilege or `log_bin_trust_function_creators` error, report the exact message.

## After the first successful deploy
Open a Railway shell on the service (or `railway run`) and run:
```
php artisan salora:preflight --strict
php artisan salora:create-platform-admin you@example.com "Your Name"   # prompts for the password
```
Do not run `salora:seed-demo` unless you want a labelled DEMO organization; it holds no real patients.

## Phone app
1. In GitHub: repo Settings > Secrets and variables > Actions > **Variables** > New: `SALORA_API` = `https://<your-domain>/api/v1`.
2. Push to any CI branch (or re-run the workflow). The `staff-app-android-build` job attaches `staff-app-debug-apk`.
3. On the phone, open the run in the GitHub app or browser, download the artifact (a zip: unzip, open `app-debug.apk`), allow installs from that source.
The APK is a debug build, valid for testing only. Artifacts expire after 14 days.

## Known limits
- Uploaded files live on the container disk and are lost on redeploy; attach a Railway volume at `/var/www/html/storage/app` before storing anything you need.
- One instance only (the scheduler runs inside the container); do not scale replicas.
- No SMS/email delivery, push notifications, backups or restore drill are set up by this.
