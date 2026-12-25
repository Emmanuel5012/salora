# Salora marketplace website

The public website of the Salora healthcare marketplace (**Nigeria only**): people search hospitals, clinics, pharmacies and laboratories, find a medicine or a test, send a booking request, or make an account to book a real time, pay for it and see their own records. It is a Next.js (App Router, TypeScript) site. The directory pages use the **public API** (`/api/v1/public/*`), which has no sign-in and no access to patient or hospital data; the account pages use the **patient API** (`/api/v1/patient/*`) as the signed-in person. See `documentation/MARKETPLACE_ARCHITECTURE.md` for what that API exposes and why.

## What is in it

| Page | What it does |
|---|---|
| `/` | Search box, the four main routes, kinds of facility, browse by state, emergency notice |
| `/facilities` | Search and filter (name, state, city, kind, service, insurance, emergency, verified) with pages |
| `/facilities/[slug]` | A listing: about, services with "from" prices and preparation notes, doctors (listed with consent; licensing body only), contact, hours, map link, request button; structured data for search engines |
| `/facilities/[slug]/book` | The booking request form (name, Nigerian mobile number, date within 60 days, time of day, optional service and doctor, short note, consent) and `/book/sent` with the reference |
| `/facilities/[slug]/book-time` | For a signed-in patient: the hospital's free times by day, service, consent |
| `/account/register`, `/account/sign-in` | Patient accounts (18 and over) |
| `/account`, `/account/bookings/[reference]` | Appointments; one booking with paying, checking a payment and cancelling |
| `/account/prescriptions`, `/bills`, `/lab-results` | Records from hospitals that connected the account; lab results only once released |
| `/account/connect`, `/account/settings` | The code to show at a hospital's desk; number, password, closing the account |
| `/medicines` | Which pharmacies report a medicine (coarse status and when it was reported; never quantities or prices; controlled medicines are never listed) |
| `/services` | Find a test, scan or other service across facilities |
| `/booking-status` | Check a request with its reference and the phone number used |
| `/privacy`, `/about` | Plain-language privacy notice and how the site works |
| `/robots.txt`, `/sitemap.xml` | For search engines (booking pages and the status page are kept out of the index) |

## Design choices that matter

- **Works without JavaScript for browsing.** Search forms are plain GET forms and pagination is plain links, so addresses can be shared and pages are indexable. The booking and status forms use Next.js server actions (they also work without JavaScript).
- **Fast on a phone.** No client-side data fetching, no images, no third-party scripts, no analytics. One cookie, only for people who sign in.
- **Calls the API from the server only.** The API address (`API_BASE_URL`) never reaches the browser. Searches are never cached (they are per visitor); a listing page and the list of states are cached for a short time.
- **The visitor's address is passed on, carefully.** The API limits requests per address. Without help it would see only this server's address and the limits would apply to everyone together. Set `TRUSTED_PROXY_HOPS` to the number of reverse proxies in front of this server; the visitor address is then taken from `X-Forwarded-For` from the end (the entries your own proxies added, never anything a visitor typed), and the API must be told to trust this server through its `TRUSTED_PROXIES` setting. With `TRUSTED_PROXY_HOPS=0` nothing is passed on. See `documentation/DEPLOYMENT_GUIDE.md`.
- **The patient's token is in an httpOnly cookie** (`salora_patient`, 14 days, Secure in production). No script can read it, and every API call is made from this server. It is SameSite=Lax because the payment page sends people back with an ordinary link.
- **Coming back from the payment page proves nothing.** The page asks the API, which asks the payment provider.
- **The phone number is never in a web address, never stored here, and never logged by this site.** It is sent in the body of a POST. The API stores it encrypted.
- **Mistakes are explained before sending**, using the same rules as the API (Nigerian mobile format, date window, consent). The API remains the authority.
- **Errors are plain words.** An unreachable API, a rate limit or a busy facility each get a human message; stack traces and raw server output are never shown.
- **Security headers** (content security policy, no framing, no sniffing, strict referrer policy, no camera/microphone/location) are set in `next.config.ts`. The policy allows inline scripts because Next.js emits them; tightening that needs a per-request nonce (not done).

## Run it

Prerequisites: Node 20+ (developed on Node 22), and the Laravel API running with some published listings (`php artisan salora:seed-demo` creates two labelled DEMO listings, medicines with stock, and a doctor).

```
cd marketplace-web
cp .env.example .env.local        # then edit if the API is not on 127.0.0.1:8000
npm install
npm run dev                       # http://localhost:3000
```

Production build: `npm run build` then `npm start`. `API_BASE_URL` must be set in production (the site refuses to start without it). `OPERATOR_NAME` and `OPERATOR_CONTACT_EMAIL` are shown on the privacy page and must be set before the site is used by the public.

## Checks

```
npm run typecheck                 # TypeScript
npm test                          # 74 tests: rules, API client, server actions, components, accessibility (axe)
SMOKE_URL=http://localhost:3000 npm run smoke     # reads every page of a running site against the demo data
```

The smoke script reads pages only; it never sends a booking request. It also checks that no internal field names appear in public pages.

## What is not done

- **No phone verification by SMS or a CAPTCHA** (they need a provider account). Requests are unverified; the facility confirms by phone. The API limits per address, per number and per facility, and a hidden field catches simple programs.
- **No notification to the facility or the requester** when a request is made or answered (needs an email or SMS provider): the facility sees it in its own system, and the requester checks the status page.
- **No reviews, medicine prices or ordering, distance search, maps, photos, or other languages.** The map link opens OpenStreetMap.
- **Colour contrast** was designed for (light and dark) but only checked by eye in a browser, not by an automated tool.
- Not yet run under load, and not deployed anywhere. The privacy page describes how the software behaves; it is not legal advice and has not been reviewed by a lawyer.
