# Authentication and Authorization (as implemented in Phase 1)

## Authentication

- **Laravel Sanctum** personal access tokens. Tokens carry an expiry (`salora.auth.token_ttl_minutes`, 8 h) and abilities.
- `POST /api/v1/auth/login` returns a token. Users with confirmed MFA receive a token with only the `mfa-pending` ability (10 min). That token can call only `POST /auth/mfa/verify`; every other route requires the `full` ability.
- `POST /auth/mfa/verify` accepts a TOTP code or a single-use recovery code, deletes the pending token and issues a full token.
- `POST /auth/refresh` rotates the token (old one is deleted).
- Sessions: `GET /auth/sessions`, `DELETE /auth/sessions/{id}` (own tokens only).
- **Lockout**: 5 failed password or MFA attempts lock the account for 15 minutes (`423`). The login response is identical for unknown email and wrong password, and a dummy hash comparison keeps timing similar.
- **Rate limits**: `auth` limiter (10/min per IP+email, 60/min per IP) on login and MFA verify; `api` limiter per user.
- **Login log**: every attempt in `login_logs` (success, failed, locked, mfa_failed).
- **MFA**: RFC 6238 TOTP (verified against the RFC test vector). The secret and recovery-code hashes are encrypted at rest (Laravel `encrypted` casts). Disabling MFA requires the password.
- Passwords: bcrypt via Laravel's `hashed` cast; minimum 12 characters with mixed case and digits for admin-created accounts.
- Not yet built: password reset and email invitations (users created without a password are `invited` and cannot log in), WebAuthn, suspicious-login alerts, OAuth 2.0 for third parties.

## Authorization

Layers, outermost first:

1. **Platform vs tenant.** `platform:<permission>` middleware guards `/api/v1/platform/*` using `users.platform_role` (`config/salora.php`). Platform roles have **no** tenant permissions, and `ResolveTenant` only admits users with an active membership, so platform staff cannot read hospital data.
2. **Module gate.** `module:<code>` middleware blocks routes for modules the organization has not subscribed to.
3. **Permission.** Spatie permissions through `Gate::authorize('<permission>')`. Roles are per organization and generated from `config/salora.php` role templates (all 16 hospital roles from the brief).
4. **Facility scope.** Users without `facilities.access_all` only see and change facilities (and their departments) they are assigned to.
5. **Resource policies** for patient-level access arrive in Phase 2 (care relationship, access grants).

Privilege guards: only an Organization Owner can assign the Owner role; users cannot change their own membership status; only roles that exist in the current organization can be assigned.

## Exceptional access

| Type | Who | Rules |
|---|---|---|
| Break-glass | A user holding `break_glass.use` (Doctor, Nurse) | Justification of at least 20 characters, max 4 hours, self-approved, written to the audit chain with the justification, **reviewable** by someone else (`audit.review_break_glass`); you cannot review your own. |
| Support access | Platform support staff | Request with justification (max 24 h); has **no effect until the organization approves** it; revocable; audited. |

In Phase 1 these grants are created, approved, reviewed, expired and audited. The patient-access policies that *honour* them are added with patients in Phase 2.

## Audit

See [DATABASE_DESIGN.md](DATABASE_DESIGN.md). Every created/updated/deleted tenant model and every auth, MFA, break-glass and platform action is chained per organization; `php artisan audit:verify` checks the chains.
