# Integration API: `/integration/v1`

Status: **partly implemented (delivery phase 2): authentication (client secret and `private_key_jwt`, optional mutual TLS), scopes, idempotency, rate limits, `GET /connection`, `POST /heartbeat`, `GET /events`, `POST /events/ack`, credential rotation and retirement, and push delivery with signing and retry. Publication (section 4) is implemented too (delivery phase 3); everything under section 5 (booking, payments, notifications) is still a proposal; `PUT /webhook` is a portal action (`PUT /api/v1/integrations/connections/{id}/webhook`), not an integration endpoint.** Only what a test has run is described as working. It is the single contract every hospital deployment uses to connect to the central platform, whether it runs in the shared cloud, in a dedicated cloud, or on the hospital's own servers (see `DEPLOYMENT_ARCHITECTURE.md`). The flows are drawn in `INTEGRATION_SEQUENCES.md`.

## 1. Conventions

- **Base address:** `https://<central-host>/integration/v1`. HTTPS only; plain HTTP is refused.
- **Format:** JSON (`application/json`), UTF-8. Times are ISO 8601 in UTC with a `Z`. Money is whole kobo (`price_from_minor`), currency `NGN`. Identifiers the hospital owns are sent as `external_id` (a string up to 64 characters of letters, digits, `-`, `_`, `.`), unique within the hospital for that resource kind.
- **Errors:** `{ "error": { "code": "...", "message": "...", "details": { ... } } }` with the HTTP status. Validation failures are `422` with `details` mapping fields to messages. Codes are stable; messages are for people.
- **Versioning:** additive changes (new optional fields, new event types, new endpoints) stay in `v1`; consumers must ignore unknown fields in responses and events. Anything else is `/integration/v2`, with `v1` served for at least 12 months after `v2` is announced. Deprecation is announced in responses (`Sunset` header) and in the heartbeat answer.
- **Idempotency:** every `POST`, `PUT`, `PATCH` and `DELETE` requires an `Idempotency-Key` header (8 to 80 characters of letters, digits, `-`, `_`, `.`, `:`). The first outcome is stored for 7 days. The same key with the same body returns the stored outcome (with `Idempotent-Replay: true`); the same key with a different body is `409 idempotency_conflict`.
- **Rate limits:** per connection and endpoint class. Over the limit: `429` with `Retry-After`. Limits are returned in `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`.
- **Request size:** 1 MiB; batches at most 100 items.
- **Tenancy:** a token is bound to one connection and so to one organization. No endpoint accepts an organization identifier; it is always the connection's.

## 2. Authentication

### 2.1 Obtaining a token (OAuth 2.0 client credentials)

`POST /oauth/token`, `Content-Type: application/x-www-form-urlencoded`

| Field | Value |
|---|---|
| `grant_type` | `client_credentials` |
| `client_id` | The connection's client id |
| `client_secret` | The secret (credential kind `client_secret`), **or** |
| `client_assertion_type`, `client_assertion` | `urn:ietf:params:oauth:client-assertion-type:jwt-bearer` and a JWT signed with the connection's registered key (`private_key_jwt`, RFC 7523; Enterprise) |
| `scope` | Optional space-separated subset of the connection's granted scopes |

Response `200`: `{ "access_token": "...", "token_type": "Bearer", "expires_in": 600, "scope": "profile:write ..." }`. There is no refresh token: the client requests a new one. A token expires after 10 minutes, is bound to the connection, and stops working at once if the connection is suspended or the credential is retired.

Failures: `401 invalid_client` (unknown client, wrong secret, retired credential), `403 connection_suspended`, `403 certificate_required` (the connection requires mutual TLS and no matching client certificate was presented), `429`.

### 2.2 Mutual TLS (optional, Enterprise)

When a connection has `mtls_required`, the TLS-terminating proxy validates the client certificate and forwards its SHA-256 fingerprint in `X-Client-Cert-Fingerprint`. The hub accepts that header only from configured proxy addresses and compares it with the fingerprint registered for the connection. Without a trusted proxy the header is ignored and the request fails `403 certificate_required`.

### 2.3 Scopes

| Scope | Allows |
|---|---|
| `profile:write` | Publish and withdraw the provider's public profile entries |
| `catalogue:write` | Publish services, tests, diagnostics, pharmacy services, departments, doctors, insurers |
| `availability:write` | Publish availability hints |
| `events:read` | Pull events and acknowledge them |
| `bookings:read` | Read a booking's minimal current record |
| `bookings:write` | Send booking decisions and status changes |
| `payments:write` | Send payment status changes for a booking |
| `notifications:write` | Ask the hub to notify a requester |
| `health:write` | Send heartbeats |
| `credentials:rotate` | Rotate the connection's own credentials |

A connection holds only the scopes granted to it by the platform when the connection was approved. A marketplace-only provider typically holds `profile:write`, `catalogue:write`, `availability:write`, `events:read`, `bookings:write`, `health:write`.

## 3. Connection and health

| Endpoint | Scope | Purpose |
|---|---|---|
| `GET /connection` | any | The connection's status, granted scopes, transport, and the minimum supported software version. |
| `POST /heartbeat` | `health:write` | Body: `{ "software_version": "1.8.2", "schema_versions": {"booking.requested": 1}, "queue_depth": 3, "sent_at": "..." }`. Answer: `{ "status": "active", "server_time": "...", "minimum_supported_version": "1.6.0", "pending_events": 2, "deprecations": [] }`. Sent every minute. The hub marks the connection `degraded` after 5 minutes without one and `offline` after 15. The difference between `server_time` and the sender's clock is recorded; a skew of more than 5 minutes is reported (signatures need a sane clock). |
| `PUT /webhook` | (portal action) | Registers the push endpoint and the subscribed event types (see 7). Not used by pull connectors. |
| `POST /credentials/rotate` | `credentials:rotate` | Creates the `next` credential and returns its secret **once**. |
| `POST /credentials/{key_id}/retire` | `credentials:rotate` | Retires a credential (a client may not retire the only active one). |

## 4. Publication (what the public may discover)

The hospital publishes only what its administrator has authorized. The client filters by the authorization before sending, and the hub filters again on receipt and stores only allow-listed fields. Every publication carries a `version` (a number that increases on each change by the hospital); the hub ignores a lower version than it holds (`200` with `outcome: "stale"`), which makes replays and reordering safe.

A publication is **not** visible to the public until the platform has reviewed the public profile (approve, reject, suspend). Changing identity or contact fields of an approved profile sends it back to review and removes the verified mark, as the marketplace does today.

### 4.1 Profile (hospital and facility entries)

`PUT /provider/profiles/{external_id}` (scope `profile:write`)

```json
{
  "version": 7,
  "parent_external_id": null,
  "display_name": "Grace Hospital",
  "facility_type": "hospital",
  "summary": "A 120-bed general hospital.",
  "description": "…",
  "state": "Lagos", "lga": "Ikeja", "city": "Ikeja",
  "address_line": "1 Example Road",
  "latitude": 6.6018, "longitude": 3.3515,
  "phone": "08031234567", "email": "info@example.ng", "website": "https://www.example.ng",
  "opening_hours": { "mon": "08:00-17:00", "sun": "Emergency only" },
  "emergency_services": true,
  "accepts_booking_requests": true,
  "booking_response_window_hours": 24,
  "insurers_accepted": ["Example Health Insurance"]
}
```

Response `200`: `{ "external_id": "...", "public_slug": "grace-hospital", "status": "pending_review", "version": 7, "outcome": "applied" }`. `facility_type` and `state` use the same lists as the public marketplace (`GET /api/v1/public/meta`). A branch sets `parent_external_id`. `DELETE /provider/profiles/{external_id}` withdraws it from the public.

Not accepted and never stored: patient data of any kind, staff personal data other than the doctor fields in 4.3, internal identifiers, licence numbers, bank details.

### 4.2 Catalogue items

`PUT /provider/items/{kind}/{external_id}` (scope `catalogue:write`), `DELETE` withdraws, and `POST /provider/items:batch` takes up to 100 `{kind, external_id, ...}` items.

`kind` is one of `service`, `lab_test`, `diagnostic`, `pharmacy`, `department`, `doctor`, `insurer`. Common fields: `profile_external_id`, `version`, `name`, `category` (the public category list), `description`, `is_active`. By kind:

| Kind | Additional fields |
|---|---|
| `service` | `price_from_minor`, `prep_instructions`, `turnaround_hours` |
| `lab_test` | `price_from_minor`, `specimen`, `prep_instructions`, `turnaround_hours` |
| `diagnostic` | `modality`, `price_from_minor`, `prep_instructions`, `turnaround_hours` |
| `pharmacy` | Services only (for example "prescription dispensing", "delivery"). Medicine availability is separate and coarse (see the marketplace documentation); **prices of medicines are not published through this contract** |
| `department` | `phone` (optional), `hours` (optional) |
| `doctor` | `full_name`, `title`, `specialty`, `bio`, `languages`, `years_experience`, `licence_body`, and **`consent_recorded: true` is required**: a doctor without it is refused. Licence numbers are not accepted |
| `insurer` | `name` (acceptance information; a policy's coverage details are not published) |

Response `200`: `{ "kind": "...", "external_id": "...", "outcome": "applied" | "stale" | "unchanged" }`. Batch (body: a JSON array): `207` with `results`, one per item and in order; an item that fails has `outcome: "error"` with its error and does not stop the others. `DELETE /provider/items/{kind}/{external_id}?profile_external_id=...` withdraws an item. A profile that was withdrawn and is published again returns to review.

### 4.3 Availability hints

`PUT /provider/availability` (scope `availability:write`): replaces the published hints for the listed targets and dates. The body also names the `profile_external_id` the targets belong to. A target that was never published is reported in `unknown_targets`, not an error; `as_of` more than 5 minutes in the future is `clock_skew`. The public sees only whether there is room (`has_capacity`), never how many places, and a hint older than 6 hours is shown as "ask the hospital".

```json
{
  "as_of": "2027-03-02T08:00:00Z",
  "granularity": "window",
  "targets": [
    { "kind": "service", "external_id": "CONSULT-GEN", "days": [
      { "date": "2027-03-03", "windows": [ { "from": "09:00", "to": "12:00", "open": 6 }, { "from": "14:00", "to": "16:00", "open": 0 } ] }
    ] }
  ]
}
```

`granularity` is `day` (only whether the day has capacity) or `window` (time windows), as the hospital authorized. Times are the facility's local time (the profile's time zone is `Africa/Lagos` unless the hospital says otherwise). Hints older than their `as_of` plus the hospital's configured freshness (default 6 hours) are shown to the public as "ask the hospital". **A hint is never a confirmation.**

## 5. Booking

### 5.1 What a request contains

**Implemented (delivery phase 4).** Delivered to the hospital as event `booking.requested` (section 6). The booking's id is the hub's, the `external_id`s are the hospital's own:

```json
{
  "booking_id": "01m9…",
  "reference": "BK-AB12CD34",
  "requester": { "name": "Ada Okafor", "phone": "08031234567" },
  "preferred_date": "2027-03-03",
  "preferred_window": "morning",
  "service": { "external_id": "CONSULT-GEN", "name": "General consultation" },
  "doctor": null,
  "note": "Please call after 2pm",
  "consent": { "at": "2027-03-02T07:55:00+00:00", "notice_version": "v1" },
  "expires_at": "2027-03-04T07:55:00+00:00"
}
```

That is all (a test asserts this exact key set). No date of birth, no address, no medical history, no identifiers. The hospital decides what to do with it inside its own system, and no patient is created by the hub or the visitor's request. The request expires at `expires_at` (the profile's `booking_response_window_hours`, at most 14 days).

### 5.2 Decisions and updates (hospital to hub)

`POST /bookings/{booking_id}/decision` (scope `bookings:write`, needs `Idempotency-Key`). One decision per booking, unless the first is a proposal. Unknown fields are refused.

| `decision` | Required fields | Optional | Result status |
|---|---|---|---|
| `accept` | `confirmed_for` (UTC, from now to 180 days ahead) | `hospital_reference` (1 to 64 of `A-Za-z0-9._/-`), `public_message` (300) | `confirmed`: the hospital's own scheduler created the booking |
| `reject` | `reason_code` (lowercase, digits, underscore; internal, not shown to the visitor) | `public_message` (shown to the visitor, so no personal or clinical details) | `declined` |
| `propose` | `proposed_for` | `public_message` | `proposed` (the visitor's page shows it as still open, with the suggested time); a later `accept` or `reject` is allowed |

A decision on a request that already has an outcome (or expired, or was cancelled by the visitor) is `409 booking_closed`; the same request retried with the same `Idempotency-Key` returns the first outcome.

`POST /bookings/{booking_id}/status` (scope `bookings:write`): `status` is `cancelled_by_hospital` (from new, proposed or confirmed; optional `reason_code`, `public_message`), `completed` or `no_show` (from confirmed only). **Not built:** `rescheduled` and `arrived`. `GET /bookings/{booking_id}` (scope `bookings:read`) returns the minimal current record (status, reference, dates, hospital reference, reason code, expiry), never the visitor's name or phone. A booking of another connection is `404 unknown_booking`.

Visitor cancellations arrive as event `booking.cancelled_by_visitor`, expiry as `booking.expired`; the hospital acknowledges and updates its own scheduler. Every status change is appended to `booking_request_history` (visitors see `status`, time and the public message only).
### 5.3 Payment status (BUILT: recorded, nothing collected)

`POST /payments/status` (scope `payments:write`): `{ "booking_id": "...", "status": "pending" | "paid" | "failed" | "refunded", "amount_minor": 500000, "currency": "NGN", "reference": "..." }`. It carries no card or bank details, and it only records the status the hospital reports; the marketplace takes no payments.

### 5.4 Notifications (BUILT: recorded and shown, not sent)

`POST /notifications` (scope `notifications:write`): the hospital asks the hub to notify the requester: `{ "booking_id": "...", "template": "booking_confirmed" | "booking_rejected" | "booking_reminder" | "booking_changed", "variables": { "when": "...", "facility_phone": "..." } }`. Only template codes and a short whitelist of variables are accepted (free text is not). **Delivery needs an SMS or email provider that is not integrated yet**: the hub records the request and the visitor's status page shows the fixed text of the template (`delivery: shown`); nothing is sent. Free text and unknown variables are refused (`422`); `when` and `facility_phone` are validated; the same notice twice is recorded once. The connection needs the `notifications:write` scope (platform grants it). The latest payment status (`payments:write`) is shown on the visitor's status page as status, amount and currency only; unknown fields (for example a card number) are refused.

## 6. Events (hub to hospital, and acknowledgements)

Envelope (the same for pull, push and in-process):

```json
{
  "event_id": "9f1c2e8a-…",
  "type": "booking.requested",
  "schema_version": 1,
  "sequence": 1042,
  "occurred_at": "2027-03-02T07:55:01Z",
  "data": { }
}
```

| Type | `data` | Hospital's expected response |
|---|---|---|
| `booking.requested` | See 5.1 | Acknowledge, then send a decision |
| `booking.cancelled_by_visitor` | `{ booking_id, reference, occurred_at }` | Acknowledge; update the scheduler |
| `booking.expired` | `{ booking_id, reference }` | Acknowledge; withdraw any provisional hold |
| `profile.review_decided` | `{ external_id, status, review_note }` | Acknowledge |
| `connection.credential_expiring` | `{ key_id, expires_at }` | Rotate |
| `connection.suspended` / `connection.reinstated` | `{ reason }` | Acknowledge |
| `platform.notice` | `{ message, severity }` | Acknowledge |

**Pull:** `GET /events?cursor=<sequence>&limit=50&wait=25` (scope `events:read`) returns `{ "events": [...], "next_cursor": 1043, "has_more": false }`, waiting up to `wait` seconds for new events (long poll). Events are returned in sequence order and stay available until acknowledged or expired.

**Acknowledge:** `POST /events/ack` (scope `events:read`): `{ "acks": [ { "event_id": "...", "result": "received" | "processed" | "failed", "error_code": null } ] }`. `received` stops redelivery; `processed` records completion; `failed` schedules a retry and counts toward the dead-letter threshold. Acknowledging an unknown or already acknowledged event is `200` (idempotent).

**Push:** the hub `POST`s the envelope to the registered HTTPS endpoint with `Salora-Signature: t=<unix>,v1=<hex>` and `Salora-Event-Id`. A `2xx` response whose body is `{ "acks": [...] }` counts as acknowledgement; any other response is a failed attempt. The receiver must verify the signature over the raw body with the webhook secret, refuse a timestamp older than 5 minutes, and treat a repeated `event_id` as a duplicate (acknowledge it again, process it once).

**Retry:** after a failed attempt, retries at about 1, 2, 4, 8, 16, 32 and 60 minutes with jitter, then hourly, for up to 24 hours (booking events: until the request's expiry), then the event is dead-lettered into an integration conflict and shown to administrators.

**Ordering:** events carry a per-connection `sequence`. The hospital must tolerate redelivery and processes by `event_id`. Booking events for different bookings are independent; for one booking they are ordered by sequence.

## 7. Signing a webhook (worked rule)

```
signed_payload = t + "." + raw_request_body
signature      = hex( HMAC_SHA256( webhook_secret, signed_payload ) )
header         = "Salora-Signature: t=" + t + ",v1=" + signature
```

During rotation the hub may send two `v1` values (one per valid secret); a receiver accepts the request if any matches. The secret is distinct from the OAuth client secret.

## 8. Error codes (stable)

`invalid_client`, `invalid_scope`, `connection_suspended`, `connection_offline_policy`, `certificate_required`, `rate_limited`, `idempotency_key_required`, `idempotency_conflict`, `validation_failed`, `payload_too_large`, `unknown_profile`, `unknown_booking`, `booking_closed` (a decision already recorded), `consent_required` (doctor without consent), `field_not_publishable`, `stale_version` (reported as an outcome, not an error), `unsupported_schema_version`, `signature_invalid`, `timestamp_out_of_window`, `replay_detected`, `clock_skew`.

## 9. Security requirements the implementation must meet

- Secrets and client assertions are never logged; request bodies are never logged; only identifiers, sizes, status and timing are.
- All comparisons of secrets and signatures are constant-time.
- A token for connection A cannot read or write connection B's events, publications, bookings or checkpoints (tested with two connections and two organizations).
- Public endpoints never expose anything not published through this contract; the key sets of public responses are asserted in tests.
- Credential and connection state changes are audited (who, when, what) without the secrets.
- Suspending a connection takes effect on the next request: tokens are checked against the connection's current status.

## 10. Conformance

Every transport (in-process, pull connector, push webhook) must pass the same conformance suite: authentication, scopes, idempotency, replay, duplicate delivery, retry and dead-letter, stale versions, publication filtering, booking decision outcomes, and heartbeat-based status changes. A deployment model is only described as supported when its transport passes the suite.
