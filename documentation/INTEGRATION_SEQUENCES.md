# Integration sequence diagrams

Status: **design diagrams for a proposed architecture; nothing shown here is implemented.** Terms and contracts are defined in `DEPLOYMENT_ARCHITECTURE.md` and `INTEGRATION_API.md`. The diagrams are Mermaid and render on GitHub and in most editors.

Participants used throughout: **Visitor**, **Site** (the marketplace website), **Hub** (the central integration hub and public API), **Gateway** (the hospital deployment's integration client or connector), **HMS** (the hospital's own application and scheduler), **Admin** (a hospital administrator), **Platform** (a platform administrator), **Edge** (TLS-terminating proxy), **DNS**.

## 1. Registering and activating a custom domain (shared SaaS)

A domain becomes active only after ownership **and** routing are verified and a certificate is served.

```mermaid
sequenceDiagram
  autonumber
  actor Admin
  participant HMS as Hospital portal and API
  participant DNS
  participant Reg as Domain registry (central)
  participant Edge

  Admin->>HMS: Register portal.hospital.com.ng (purpose staff_portal)
  HMS->>Reg: Create domain, status pending_verification, issue token
  Reg-->>HMS: TXT name, TXT value, CNAME target (shown once)
  HMS-->>Admin: DNS instructions
  Admin->>DNS: Create TXT and CNAME records
  loop on a schedule, and when Admin presses Check now
    Reg->>DNS: Resolve TXT _salora-verification.portal.hospital.com.ng
    DNS-->>Reg: TXT records
  end
  Note over Reg: token matches, so status ownership_verified
  Reg->>DNS: Resolve portal.hospital.com.ng
  DNS-->>Reg: CNAME to the edge
  Note over Reg: routing verified, so status certificate_pending
  Edge->>Reg: May I issue a certificate for portal.hospital.com.ng? (shared secret)
  Reg-->>Edge: Yes (both proofs done and not suspended)
  Edge->>Edge: Obtain certificate from the ACME provider
  Reg->>Edge: TLS check of the hostname (issuer, names, expiry)
  Edge-->>Reg: Valid certificate
  Note over Reg: status active, audited
  Reg-->>HMS: Domain active
  HMS-->>Admin: Active, certificate expires on ...
```

If either proof is missing the edge's question is answered "no", the domain does not route, and no certificate is issued.

## 2. A request on a custom domain: the Host is presentation, not authority

```mermaid
sequenceDiagram
  autonumber
  actor User
  participant Edge
  participant App as Application
  participant Reg as Domain registry

  User->>Edge: GET https://portal.hospital-a.com.ng/
  Edge->>App: Forward with Host portal.hospital-a.com.ng (from a trusted proxy)
  App->>Reg: Is this an active domain?
  alt not active or unknown
    Reg-->>App: no
    App-->>User: 404 (no tenant code ran)
  else active
    Reg-->>App: candidate organization A (branding only)
    App-->>User: Sign-in page branded for A
  end
  User->>App: Sign in as a user who belongs to organization B only
  App->>App: Authenticate, load memberships of the user
  Note over App: The membership rule decides. Organization A is only a hint, so there is no membership in A.
  App-->>User: 403 You are not a member of this organization
  User->>App: Any request with X-Organization: A or a body field naming A
  App-->>User: 403 (a client-supplied tenant is never authority)
```

## 3. Connecting a hospital deployment to the hub

```mermaid
sequenceDiagram
  autonumber
  actor Admin
  participant HMS as Hospital deployment
  participant GW as Gateway
  participant Hub
  actor Platform

  Admin->>HMS: Request marketplace connection
  HMS->>Hub: Connection request (organization, deployment instance, transport)
  Platform->>Hub: Review and approve, grant scopes
  Hub-->>HMS: client_id and the secret, shown once
  Admin->>GW: Store the secret in the deployment's secret store
  loop every 10 minutes (token lifetime)
    GW->>Hub: POST /oauth/token (client credentials)
    Hub-->>GW: Bearer token (10 min, scopes of this connection only)
  end
  loop every minute
    GW->>Hub: POST /heartbeat (version, schema versions, queue depth)
    Hub-->>GW: status, minimum supported version, pending events
  end
  Note over Hub: No heartbeat for 5 min, so degraded. For 15 min, so offline, and the public sees "not taking online requests".
```

## 4. Publishing a provider profile, with review

```mermaid
sequenceDiagram
  autonumber
  actor Admin
  participant HMS as Hospital HMS
  participant GW as Gateway
  participant Hub
  participant Pub as Published provider data
  actor Platform
  participant Site as Public API and website

  Admin->>HMS: Choose which fields are public, edit the profile, save
  HMS->>HMS: Write profile change and an outbox event in ONE transaction
  GW->>HMS: Read pending outbox events
  GW->>GW: Filter to the authorized fields (allow-list)
  GW->>Hub: PUT /provider/profiles/main (version 7, Idempotency-Key)
  Hub->>Hub: Validate, filter again, compare version
  alt version lower than the stored one
    Hub-->>GW: 200 outcome stale
  else newer
    Hub->>Pub: Upsert as pending_review (identity or contact change removes the verified mark)
    Hub-->>GW: 200 outcome applied, status pending_review
  end
  GW->>HMS: Mark the event acknowledged
  Platform->>Hub: Approve (and optionally verify)
  Hub->>Pub: status published
  Hub-->>GW: event profile.review_decided
  Site->>Pub: Public search reads published profiles only
```

## 5. Publishing availability hints

```mermaid
sequenceDiagram
  autonumber
  participant HMS as Hospital scheduler (authoritative)
  participant GW as Gateway
  participant Hub
  participant Site as Public website
  actor Visitor

  HMS->>HMS: Slots change (booked, cancelled, schedule edited): outbox event in the same transaction
  GW->>Hub: PUT /provider/availability (as_of, granularity window, targets)
  Hub-->>GW: 200 applied
  Visitor->>Site: Look at a service
  Site->>Hub: Read published hints
  alt hint is fresher than the freshness window
    Site-->>Visitor: "Usually has openings on 3 March morning (as of 08:00)"
  else older
    Site-->>Visitor: "Ask the hospital for times"
  end
  Note over Site: A hint is never a confirmation. Only the hospital's scheduler can confirm.
```

## 6. Booking, hospital reachable by webhook (happy path)

```mermaid
sequenceDiagram
  autonumber
  actor Visitor
  participant Site
  participant Hub
  participant GW as Gateway (webhook receiver)
  participant HMS as Hospital scheduler
  participant Notif as Notification provider (not integrated yet)

  Visitor->>Site: Submit request (name, phone, service, preferred day, consent)
  Site->>Hub: POST booking request (client address forwarded)
  Hub->>Hub: Validate, limits, store encrypted, write outbound event IN THE SAME TRANSACTION
  Hub-->>Site: 201 reference BK-AB12CD34, status new
  Site-->>Visitor: Reference, "not a confirmed appointment"
  Hub->>GW: POST event booking.requested (Salora-Signature, Salora-Event-Id)
  GW->>GW: Verify signature, check timestamp, check event id not seen
  GW->>GW: Record the event id (inbox) before processing
  GW-->>Hub: 200 acks [received]
  Hub->>Hub: Event status acknowledged
  GW->>HMS: Validate against the AUTHORITATIVE scheduler (slot, provider, service)
  alt can be booked
    HMS->>HMS: Create the booking in the hospital's own system
    HMS-->>GW: confirmed time and the hospital's reference
    GW->>Hub: POST /bookings/{id}/decision accepted (Idempotency-Key)
    Hub->>Hub: Update request, append status history
    Hub->>Notif: Notify the visitor (template booking_confirmed)
  else cannot be booked
    HMS-->>GW: reason code
    GW->>Hub: POST /bookings/{id}/decision rejected (reason, public message)
    Hub->>Hub: Update request, append status history
    Hub->>Notif: Notify the visitor (template booking_rejected)
  end
  Visitor->>Site: Check status with reference and phone
  Site->>Hub: POST lookup
  Hub-->>Site: confirmed for ... or declined with the hospital's message
```

## 7. Booking, on-premises hospital using the outbound connector

The hospital exposes nothing: the connector dials out and fetches work.

```mermaid
sequenceDiagram
  autonumber
  participant Hub
  participant Conn as Outbound connector (on the hospital network)
  participant HMS as Hospital system and database

  Hub->>Hub: booking.requested event stored (pending), sequence 1042
  loop long poll (wait up to 25 s)
    Conn->>Hub: GET /events?cursor=1041&wait=25 (bearer token)
    alt nothing new
      Hub-->>Conn: 200 empty after the wait
    else events waiting
      Hub-->>Conn: 200 events [1042], next_cursor 1042
    end
  end
  Conn->>Conn: Record event id (inbox), then process
  Conn->>Hub: POST /events/ack [received]
  Conn->>HMS: Validate and create the booking (inside the hospital network)
  HMS-->>Conn: accepted or rejected
  Conn->>Hub: POST /bookings/{id}/decision
  Conn->>Hub: POST /events/ack [processed]
  Note over Conn,HMS: The hospital database and server are never reachable from outside.
```

## 8. Rejection, a proposed time, and expiry

```mermaid
sequenceDiagram
  autonumber
  actor Visitor
  participant Hub
  participant GW as Gateway
  participant HMS

  Hub->>GW: booking.requested
  GW->>HMS: Validate
  alt hospital proposes another time
    HMS-->>GW: proposed start
    GW->>Hub: decision proposed (start, message)
    Hub-->>Visitor: Status shows the proposed time
    GW->>Hub: decision accepted (after the visitor and hospital agree by phone)
  else nobody decides in time
    Hub->>Hub: Request reaches its expiry (14 days)
    Hub->>GW: booking.expired
    GW->>HMS: Withdraw any provisional hold
    GW->>Hub: ack processed
    Hub-->>Visitor: Status shows expired
  end
  Note over Hub: Every transition appends to the booking status history with its source.
```

## 9. Duplicate delivery, retry and dead letter

```mermaid
sequenceDiagram
  autonumber
  participant Hub
  participant GW as Gateway
  participant HMS

  Hub->>GW: event E1 (attempt 1)
  GW->>GW: Record E1 in the inbox
  GW->>HMS: Process E1 (booking created)
  GW--xHub: acknowledgement lost (timeout)
  Note over Hub: No acknowledgement, so attempt 2 after about 1 minute
  Hub->>GW: event E1 (attempt 2)
  GW->>GW: E1 already in the inbox, so DO NOT process again
  GW-->>Hub: ack received (duplicate)
  Hub->>Hub: E1 acknowledged
  Note over Hub,GW: Now suppose the hospital is down for a day
  Hub->>GW: event E2 (attempts at 1, 2, 4, 8, 16, 32, 60 minutes, then hourly)
  GW--xHub: no answer
  Hub->>Hub: 24 hours (or the request expiry) reached, so E2 is dead-lettered
  Hub->>Hub: Open an integration conflict, visible to the hospital administrator and the platform
  Note over Hub: The visitor's status stays honest: not yet answered, then expired.
```

## 10. Credential rotation with overlap

```mermaid
sequenceDiagram
  autonumber
  actor Admin
  participant GW as Gateway
  participant Hub

  Hub->>GW: event connection.credential_expiring (or Admin decides to rotate)
  GW->>Hub: POST /credentials/rotate (current credential)
  Hub->>Hub: Create next credential, keep active valid
  Hub-->>GW: new secret, shown once
  Admin->>GW: Switch the gateway to the new secret
  GW->>Hub: POST /oauth/token with the new secret
  Hub-->>GW: Token, the new credential becomes active
  GW->>Hub: POST /credentials/{old_key_id}/retire (after the overlap)
  Hub-->>GW: 200
  Note over Hub: An attempt with the retired secret now fails invalid_client. Everything is audited without the secrets.
```

## 11. Disconnection and reconnection

```mermaid
sequenceDiagram
  autonumber
  participant Hub
  participant GW as Gateway
  participant HMS
  actor Visitor

  GW->>Hub: heartbeat (last one at 10:00)
  Note over GW: The hospital loses its internet connection at 10:01
  HMS->>HMS: Changes keep being written to the local outbox (no loss)
  Note over Hub: 10:05 degraded, 10:15 offline
  Visitor->>Hub: Looks at the hospital
  Hub-->>Visitor: "Not taking online requests right now. Please call."
  Note over GW: Connection returns at 12:30
  GW->>Hub: POST /oauth/token, then heartbeat
  Hub->>Hub: status active again
  GW->>Hub: GET /events?cursor=<last acknowledged> (catch up)
  Hub-->>GW: Events that waited (those not expired)
  GW->>Hub: Send the outbox in order (idempotent by event id and version)
  alt events pruned or versions disagree
    GW->>Hub: Full re-publication of authorized data
    Hub->>Hub: Reconcile, record any difference as an integration conflict
  end
  Hub->>Hub: Update the sync checkpoint per stream
```

## 12. Shared SaaS: the same contract in process

```mermaid
sequenceDiagram
  autonumber
  participant HMS as Shared HMS (hms role)
  participant GW as Gateway (in-process transport)
  participant Hub as Hub handlers (central role)

  HMS->>GW: Outbox event (same transaction as the change)
  GW->>Hub: Call the hub handler with the SAME envelope and validation
  Hub-->>GW: The SAME response and error codes
  Note over HMS,Hub: No network call, but identical payload schemas, scopes, idempotency, events and acknowledgements. The conformance suite runs against this transport too.
```

## 13. A visitor cancels

```mermaid
sequenceDiagram
  autonumber
  actor Visitor
  participant Site
  participant Hub
  participant GW as Gateway
  participant HMS

  Visitor->>Site: Cancel with reference and phone
  Site->>Hub: POST cancel
  Hub->>Hub: Status cancelled_by_visitor, history appended, event written in the same transaction
  Hub-->>Site: 200
  Hub->>GW: booking.cancelled_by_visitor
  GW->>HMS: Release the slot or booking
  GW->>Hub: ack processed
  opt the hospital had already accepted
    HMS-->>GW: slot released
    Note over GW,Hub: No status update is sent back: the visitor cancelled, so the history already says cancelled_by_visitor
  end
```
