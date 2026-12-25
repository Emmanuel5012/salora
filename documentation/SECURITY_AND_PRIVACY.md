# Security and Privacy

This describes what the software does and what it does not. It is not a legal opinion. The design reference is the Nigeria Data Protection Act 2023 and its regulations; **nothing here certifies compliance**. An organization deploying Salora must take its own legal advice (lawful basis, DPO, registration, breach notification, cross-border transfer, retention schedules) and have the deployment independently assessed.

## 1. What the software enforces

**Tenant isolation.** Every tenant row carries `organization_id`. The tenant is taken only from the authenticated user's membership (the `X-Organization` header can only select among their own memberships). A global scope fails closed (no tenant = no rows). Composite foreign keys `(organization_id, id)` make a cross-tenant reference impossible at the database level. Platform staff are not tenant members and never receive hospital data through platform routes; support access needs an organization-approved, time-limited grant.

**Authentication.** Sanctum bearer tokens with rotation on refresh, device sessions that can be listed and revoked, lockout after 5 failures for 15 minutes, per-IP and per-account rate limits, in-house TOTP MFA (enrolment, confirmation; MFA-pending tokens can only complete MFA). Passwords are hashed (bcrypt, 12 rounds). Break-glass access is read-only, needs a written justification, is time-limited (4 h) and is flagged for review.

**Authorization.** Spatie roles and permissions per organization (16 role templates), checked on the server for every route. Facility scope is enforced on every facility-bound query: staff see only the facilities they are assigned to unless they hold `facilities.access_all`. Records the caller may not see answer `404`, not `403`. Clinical free text is shown only to users with `encounters.manage`.

**Audit.** A per-organization, hash-chained, append-only audit log (database triggers reject UPDATE and DELETE); `php artisan audit:verify` recomputes the chains. PHI values are masked as `[phi]` in audit entries: the log proves that a field changed, who changed it and when, without becoming a second copy of the data. Reading sensitive records (clinical notes, admissions, policies, break-glass use) is audited.

**Data at rest.** PHI text fields (notes, complaints, reasons, indications, member numbers, licence numbers, requester names and phones) use application-level encryption (`APP_KEY`, AES-256-CBC via Laravel). Exact lookups on encrypted identifiers use an HMAC blind index. Database disk encryption, backups encryption and TLS to the database are **deployment responsibilities** (section 4).

**Integrity of records.** Clinical notes, lab results, imaging reports, stock movements, dispensing records, journal entries, payments, checklists, bed history and attendance are append-only or versioned and protected by database triggers where the history must not be rewritten. Money is integer minor units with a double-entry ledger; a reconcile report proves the books agree with the invoices and claims.

**Transport and browser hardening.** The API sends `X-Content-Type-Options`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, a deny-all CSP, a restrictive Permissions-Policy, HSTS over HTTPS, and `Cache-Control: no-store` on every non-public response. CORS allows only origins listed in `CORS_ALLOWED_ORIGINS`; credentials are never allowed cross-origin. Error responses use one envelope and never include stack traces when `APP_DEBUG=false`.

**Abuse controls.** Rate limits on login, the authenticated API and the public marketplace (per IP; lookups and booking requests have separate limits); caps per phone number and per facility per day on public booking requests; a honeypot field; payment callbacks authenticated by signature with idempotent processing.

## 2. Public marketplace privacy

The public API reads only marketplace tables through explicit allow-lists, so it cannot expose clinical or patient data. Listings are opt-in and reviewed by the platform; doctors are listed only with recorded consent and licence numbers are never published. Booking requests create no patient record; personal details are encrypted, expire after 14 days if unanswered, and are erased 90 days after closing (`marketplace:maintain-requests`). The booking form carries a consent statement (notice version `v1`) and warns against entering medical details or using it in an emergency. See MARKETPLACE_ARCHITECTURE.md.

## 2b. Patient accounts

- Patient accounts sit outside every hospital and use their own guard and token ability. Name, phone and date of birth are encrypted.
- **A record opens only after a hospital's staff connect the account**, using a short-lived, single-use code from the patient's phone after checking ID. A different name or date of birth needs a second, recorded confirmation. Booking, paying and being registered as a patient do not open anything.
- A lab result is visible only while its current verification has been released by a clinician. A correction hides it again.
- Payment details are typed on the payment provider's page, never on Salora. A booking counts as paid only after the server has asked the provider, and the amount, currency and reference match. Only the platform can set the account that receives the money.
- **Gaps:** email addresses and phone numbers of patients are not verified, there is no password reset and no two-step sign-in for patients (all need an email/SMS provider), and the phone app has no PIN of its own.

## 3. What the software does NOT do (known gaps)

- **No SMS/OTP or CAPTCHA** on public booking requests (needs vendor accounts); anyone can type another person's number into the form. Mitigations are rate limits, caps and staff call-backs.
- **MFA is optional** per user and not yet enforceable per role or per organization.
- **Email verification is not built**, and there is no SMS or push delivery. Password reset and invitations send ONE kind of email (a one-time code) through the configured Laravel mailer; no mail provider has been connected or tested here (see DEPLOYMENT_GUIDE section 2). With the default `log` mailer the code is written to the server log, which is only acceptable for development.
- **Secrets storage:** secrets live in environment variables. Rotating `APP_KEY` makes existing encrypted data and blind indexes unreadable until re-encrypted; no rotation tool exists.
- **Allergy and interaction checking** is by ingredient name only, with no bundled interaction data; it is decision support, not a substitute for clinical judgement.
- **No data-subject tooling:** no export of "all data about this person", no erasure workflow (clinical records are retained by design; legal retention rules are the organization's to define), no consent-management UI beyond the recorded patient consents.
- **No malware scanning** of uploaded files (uploads are type-checked by content and size-limited only).
- **No intrusion detection, WAF or DDoS protection** at the application layer; put the API behind a reverse proxy/WAF.
- **Offline/mobile clients do not exist yet**; device encryption and remote wipe requirements for them are in OFFLINE_SYNCHRONIZATION.md.
- **Penetration test and security review by an independent third party have not been done.** Automated checks so far: an adversarial code review of every phase by a separate reviewer, `composer audit --no-dev` (clean when last run), and the test suite (tenant-isolation and authorization tests on every module).

## 3b. Customer domains and the edge

- A hostname becomes active only after **both** proofs (TXT record for ownership, CNAME or address for routing) and a certificate check; nothing else sets it active. The verification token is stored encrypted, shown only while pending, and erased once ownership is proven.
- A hostname belongs to one organization. A refusal never says who holds it. A removed hostname stays reserved for 30 days.
- The edge asks `GET /api/internal/domains/allowed` before obtaining a certificate, with a shared secret compared in constant time; with no secret configured the endpoint refuses everything. Restrict it to the edge at the network level too.
- Host header is never trusted for authorization (see `MULTI_TENANCY.md`).
- **Known gaps:** real DNS and real certificate issuance are verified only in staging (not yet done); the certificate monitor reports state and warns, it does not renew; DNS-rebinding/CAA policy is not enforced; the integration gateway protections in `DEPLOYMENT_ARCHITECTURE.md` section 6 are not built yet.

## 3c. The integration gateway

- Machine credentials only (no user sessions): client secrets are random 256-bit values stored as SHA-256 hashes and shown once; webhook signing secrets are stored encrypted (the hub must sign with them) and shown once; `private_key_jwt` needs no shared secret (RS256 only, 2048-bit minimum, one-time `jti`, 5-minute lifetime). All secret and signature comparisons are constant-time.
- A connection is bound to one organization; no endpoint accepts an organization id. Tokens are stateless but re-validated against the live connection and credential on each request. A connection whose token is stolen is cut off by suspension on the next request.
- Event payloads are encrypted at rest, never written to logs or delivery logs, and never shown in admin views (metadata only). Dead-letter conflicts hold no payload.
- Webhook targets must be https, a public hostname (no IP literal, no internal name), standard port; redirects are not followed.
- The connector keeps the visitor's name and phone only in the hospital's own database (encrypted) and in the hub's event payload; it does not write them to logs by design (not yet tested on the connector side). Its client secret belongs in the hospital's environment, not in a file in the repository.
- **Known gaps:** push delivery is untested against a real network receiver; the events table is protected from edits by the model, not a database trigger; mutual TLS depends on a correctly configured trusted proxy; no external penetration test; rate limits are per application node when the cache is not shared (use a shared cache in production).

## 3a. Password reset and invitations

Both use the same one-time code (`POST /auth/password/forgot`, `POST /auth/password/reset`; an administrator can resend an invitation with `POST /users/{membershipId}/invite`).

- The code is 10 characters from an alphabet without look-alikes (about 50 bits), shown as `XXXXX-XXXXX`. Only a keyed hash (HMAC-SHA256 with the application key) is stored; the code is never logged by the application and is not in any response.
- It works once. A reset code expires after 30 minutes, an invitation after 72 hours. Asking again replaces the earlier code. Five wrong guesses kill the active code.
- Asking for a code answers the same for an unknown address, a suspended account and a real one (`202`), and the work done is similar, so the endpoint cannot be used to find out who has an account. Rate limits: 5 requests per hour per address and 20 per hour per network for asking; the usual sign-in limiter for setting the password. Every failure to set a password answers with the same `422 invalid_code`.
- Setting the password applies the same strength rule as everywhere (12+ characters, upper and lower case, a number), ends every signed-in session of that person, clears any lockout and activates an invited account. It does NOT switch off two-step sign-in.
- Requests and outcomes are recorded in `login_logs` (`password_reset_requested`, `password_reset`, `password_reset_failed`) and in the audit trail.
- A person added by an administrator WITHOUT a password starts `invited` and cannot sign in until they set one. An administrator who chooses the password sends no invitation.
- Limits: anyone with access to the person's mailbox can reset the password (as with any email-based reset); the code is only as private as the email account. A reset does not notify the person by a second channel.

## 4. Deployment responsibilities

TLS everywhere (including to MySQL and Redis); encrypted database storage and encrypted, tested backups; least-privilege database user; secrets in a secret manager, never in the repository; restrict the admin and platform routes by network where possible; set `TRUSTED_PROXIES` correctly; keep PHP, Laravel and dependencies patched (`composer audit` in CI); centralised log shipping with PHI-free logs (keep request bodies out of logs); run `php artisan salora:preflight` on every deploy. See DEPLOYMENT_GUIDE.md.

## 5. Incident response (outline an organization should complete)

Detect (audit anomalies, `audit:verify` failure, failed-login spikes) -> contain (revoke tokens/sessions, suspend the organization or listing, rotate secrets) -> assess what personal data was involved using the audit log -> notify the regulator and affected people within the legal deadline (the organization's decision and responsibility) -> recover from backup -> review. The audit chain and append-only tables exist to make the "what was touched" question answerable.

## 6. Reporting a vulnerability

Define a security contact address and disclosure policy before launch; none is set in this repository.
