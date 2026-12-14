# Salora administration portal

A Next.js (App Router, TypeScript) portal for **hospital administrators** and **platform staff**. It sits in front of the existing admin API and adds no data of its own.

| Area | Screens |
|---|---|
| Hospital | `/hospital/connection` (health, events, credentials, webhook, conflicts), `/hospital/deployment` (deployment, domains and DNS instructions) |
| Platform | `/platform/connections`, `/platform/profiles`, `/platform/domains`, `/platform/deployments` |

## How it is built

- **Server-side only.** The API address and token never reach the browser JavaScript. Sign-in stores the API token in an httpOnly, SameSite=Strict cookie (Secure in production); pages and server actions call the API.
- **The API decides.** Menus follow the permissions returned by `auth/me`, but every change is checked again by the API; a refusal is shown as "You do not have permission".
- **One-time secrets** (client secret, webhook secret) appear in the result of the action that created them and nowhere else.
- **No payloads.** Events are shown as metadata only.
- Identifiers are validated before they become part of an API path; filters are matched against known values.

## Run

```powershell
cd admin-web
npm install
copy .env.example .env.local
npm run dev        # http://localhost:3100
npm test
npm run build
```

## Not done

Hospital booking-inbox screen, package screens (delivery phase 7), a switcher for people in several organizations (the first active membership is used), browser end-to-end tests in CI, an accessibility audit.
