# Staging on Azure

Status: **written, not yet executed.** The container image is built by CI but has not been run on a host, so the first start is its first test. Portal menu names may differ slightly from those below. Staging only; production needs its own review.

Layout: GitHub Actions builds the backend image and publishes it to GitHub Container Registry (`ghcr.io/<owner>/salora-backend:staging`, on every push to the `staging` branch). Azure App Service (Linux, container) runs it. Azure Database for MySQL Flexible Server holds the data. No secrets are in the image or the repository; they are App Service settings.

## 1. Resource group
Portal > Resource groups > Create: `salora-staging`, a region close to Nigeria that your subscription allows (try South Africa North, then West Europe or UK South). Keep **everything below in the same region**. If a service refuses the region, pick another and repeat.

## 2. MySQL server
Create **Azure Database for MySQL Flexible Server**:
- Name e.g. `salora-staging-db`, MySQL **8.0**, workload **Development**, compute **Burstable B1ms**, smallest storage, backups on defaults.
- Set an admin username and a strong password. Save the password in your password manager (not in chat, not in git).
- Networking: **Public access**, tick **Allow public access from any Azure service**. (Staging only; do not add `0.0.0.0/0`.)
After it is created, open **Server parameters** and set:
- `log_bin_trust_function_creators` = **ON** (the migrations create triggers)
- `require_secure_transport` = **OFF** (simplest for staging; the app connects without a CA file)
Save, and let it restart if asked. Then **Databases > Add**: `salora`.

## 3. Generate the application key (on your PC)
```powershell
cd "D:\Desktop Items\Documents (D)\Salora\backend"; php artisan key:generate --show
```
Copy the value (starts `base64:`) into your password manager. **Losing it loses all encrypted data.**

## 4. Get the first image published
The image is published when CI runs on `staging`. Check GitHub > Actions > latest `ci` run on `staging` > job `backend-image` is green. Then GitHub > your profile > **Packages** > `salora-backend` > Package settings > **Change visibility > Public** (the image holds no secrets; this lets Azure pull it without a token). Do this once.

## 5. Web App
Create **Web App**:
- Publish **Container**, OS **Linux**, same region and resource group. Name e.g. `salora-staging-api` (becomes `https://salora-staging-api.azurewebsites.net`).
- Pricing plan: the cheapest paid Linux plan that your credit allows (B1). The Free tier cannot run containers.
- Container tab: image source **Other container registries**, access **Public**, registry server `https://ghcr.io`, image `<github-owner-lowercase>/salora-backend`, tag `staging`.
Create it.

## 6. Application settings
Web App > **Settings > Environment variables > App settings**. Add (values in angle brackets are yours):

| Name | Value |
|---|---|
| `WEBSITES_PORT` | `8080` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | the value from step 3 |
| `APP_URL` | `https://<your-app-name>.azurewebsites.net` |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST` | `<server-name>.mysql.database.azure.com` |
| `DB_PORT` | `3306` |
| `DB_DATABASE` | `salora` |
| `DB_USERNAME` | the admin username |
| `DB_PASSWORD` | the admin password |
| `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` | `database` |
| `TRUSTED_PROXIES` | `*` |
| `LOG_CHANNEL` | `stderr` |
| `MAIL_MAILER` | `log` (nothing is delivered until a provider is chosen) |
| `MARKETPLACE_SITE_URL` | `https://<marketplace-site>.azurewebsites.net` once that site is hosted (where the payment page sends people back) |
| `FINANCE_GATEWAY`, `PAYSTACK_SECRET_KEY` | only to try online payment: `paystack` and the Paystack **test** key. Leave out and patients pay at the hospital |

Apply, then **Settings > Configuration > Health check**: path `/api/v1/health`. Also turn **Always on** ON.

## 7. First start
Overview > **Restart**. Watch **Monitoring > Log stream**. The container migrates, seeds reference data, then serves. The first start takes a few minutes. Open `https://<your-app-name>.azurewebsites.net/api/v1/health`: it should answer OK. If the log shows an error, copy the exact message (without secrets) to me.

## 8. Operator account
Web App > **Development Tools > SSH** > **Go** (use the one opened from the *app*, not the `scm.../webssh/host` page, which is Azure's own machine). The container image runs an SSH server for this on port 2222; Azure signs in for you. Then:
```
cd /var/www/html
php artisan salora:preflight --strict
php artisan salora:create-platform-admin you@example.com "Your Name"
```
The last command prompts for a password; do not script it. Afterwards run `chown -R www-data:www-data storage bootstrap/cache` so files created by root are still writable by the web server.

## 9. Phone app
1. GitHub repo > Settings > Secrets and variables > Actions > **Variables** > New: `SALORA_API` = `https://<your-app-name>.azurewebsites.net/api/v1`.
2. Re-run the latest `ci` workflow (or push a commit). Job `phone-app-android-build` attaches `salora-staff.apk` and `salora-patient.apk`. For the patient app also set the variable `SALORA_SITE` to the address of the marketplace website (its privacy notice).
3. On the phone: sign in to GitHub in the browser, open the run, download the APK under Artifacts, open it, allow installs from that source. If the phone refuses to install it over an earlier copy, uninstall that copy first (each run signs with a new test key); send any vitals saved offline before that. Debug build, for testing only; artifacts expire after 14 days.

## Demo organization
In the SSH console: `php artisan salora:seed-demo --allow-production` (once; it prints one generated password, shown once). The demo is suspended automatically 72 hours later by the hourly scheduler (it runs inside the container); data is kept. A platform operator extends it from the admin portal (Organizations > Extend 72 hours), or reactivates or suspends any organization there.

Before showing it to a client, press **Load demo data** on the same page: it fills every department with invented work for today, and the eight weeks before with visits, bills and payments for the reports, and gives the demo a fresh 72 hours. If the answer says that some earlier days are still to come, press it once more. The accounts keep their password unless you tick the box for a new one, which is then shown once. The demo made by the command above, also an older and smaller one, is filled the same way.

## Admin portal (`admin-web`) against staging
The portal is not hosted yet. Run it on your PC, pointed at the staging API (its server makes the API calls, so no CORS setup is needed):
```powershell
cd "D:\Desktop Items\Documents (D)\Salora\admin-web"; $env:API_BASE_URL="https://<your-app>.azurewebsites.net/api/v1"; npm run dev
```
Then open http://localhost:3100 and sign in with the platform admin created in step 8.

## The two websites (admin portal and public marketplace)
CI builds one image for each site and publishes them to GitHub Container Registry on every push to `staging`: `ghcr.io/<owner>/salora-admin-web:staging` and `ghcr.io/<owner>/salora-marketplace-web:staging`. Both call the API from their own server, so the API needs no CORS setting for them.

For **each** site (admin: name e.g. `salora-staging-admin`; marketplace: e.g. `salora-staging-site`):
1. GitHub > your profile > Packages > the package (`salora-admin-web`, `salora-marketplace-web`) > Package settings > **Change visibility > Public** (once; the images hold no secrets).
2. Azure > Create **Web App**: Publish **Container**, Linux, same resource group and region, and **reuse the existing App Service plan** (no extra cost). Container tab: **Other container registries**, Public, server `https://ghcr.io`, image `<github-owner-lowercase>/salora-admin-web` (or `salora-marketplace-web`), tag `staging`.
3. **Environment variables > App settings**:

| Name | Admin portal | Marketplace |
|---|---|---|
| `WEBSITES_PORT` | `8080` | `8080` |
| `API_BASE_URL` | `https://<api-app>.azurewebsites.net/api/v1` | same |
| `SITE_URL` | not used | `https://<this-site>.azurewebsites.net` |
| `OPERATOR_NAME` | not used | the legal name shown on the privacy page |
| `OPERATOR_CONTACT_EMAIL` | not used | a contact email for privacy requests |
| `TRUSTED_PROXY_HOPS` | not used | `1` (Azure's front end is one proxy; lets the API rate-limit per visitor) |

4. Apply, then **Restart app**. Open `https://<admin-app>.azurewebsites.net/login` and `https://<site-app>.azurewebsites.net/`. The admin portal signs in with the platform admin. Sign-in cookies are marked Secure, which works because Azure serves HTTPS; never set `ADMIN_INSECURE_COOKIES` on a hosted portal.

The marketplace shows only listings that have been published; the demo seeds two. The privacy page needs `OPERATOR_NAME` and `OPERATOR_CONTACT_EMAIL` before real visitors use it.

## Updating staging
Push to the `staging` branch; CI publishes a new image. Then Web App > Restart (or enable **Deployment Center > Continuous deployment** so Azure pulls the new image itself).

## Cost control
Stop the Web App and the MySQL server when idle (both have a Stop button); delete the resource group `salora-staging` when you are finished. Watch **Cost Management** for your remaining credit.

## Known limits
- Uploaded files live on the container disk and are lost on restart or redeploy; nothing you need should be stored yet.
- One instance only (the scheduler runs inside the container); do not scale out.
- TLS to MySQL is off and the database is reachable from any Azure service: acceptable for staging with no real patient data, not for production.
- No SMS/email delivery, push notifications, backups or restore drill are set up by this.
