# Salora marketplace website

The public website of the Salora healthcare marketplace (**Nigeria only**): people search hospitals, clinics, pharmacies and laboratories, find a medicine or a test, send a booking request, or make an account to book a real time, pay for it and see their own records. It is a Next.js (App Router, TypeScript) site. The directory pages use the **public API** (`/api/v1/public/*`), which has no sign-in and no access to patient or hospital data; the account pages use the **patient API** (`/api/v1/patient/*`) as the signed-in person. See `documentation/MARKETPLACE_ARCHITECTURE.md` for what that API exposes and why.

## What is in it

| Page | What it does |
|---|---|
| `/` | Search box with suggestions, ten kinds of care, verified listings, how booking works, browse by state, emergency notice |
| `/search` | One search over facilities, doctors, services and medicines; choosing one kind goes to its own page |
| `/doctors`, `/facilities/[slug]/doctors/[id]` | Doctors by name, specialty and place; one doctor's page |
| `/care/[kind]` | Ambulance, home care, telemedicine, health packages: services facilities list under that name, and what Salora does not do |
| `/insurance` | Insurers that listings say they accept |
| `/saved` | Places saved with the heart, kept only in this browser |
| `/suggest` | JSON for the search box, asked by the page itself |
| `/facilities` | Search and filter (name, state, city, kind, service, insurance, can be booked online, emergency, verified) with pages |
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

## Design

Everything visual is in `src/app/globals.css`: colours, spacing and radii are variables at the top, then one block per part of the page. Icons are drawn in `src/components/icon.tsx`. The font is Plus Jakarta Sans, fetched once when the site is built and served from the site itself. The menu, the "More" list and the filters are browser popovers that the stylesheet lays out in the page on wide screens, so there is one copy of each and they open without JavaScript.

## Design choices that matter

- **Says only what is known.** Unchecked listings say "Not verified yet"; there are no ratings, distances or photos because no such data exists; initials stand in for logos.
- **Works without JavaScript for browsing.** There are no loading placeholders for whole pages, because without JavaScript they would never go away; a thin bar shows that a search is running. Search forms are plain GET forms and pagination is plain links, so addresses can be shared and pages are indexable. The booking and status forms use Next.js server actions (they also work without JavaScript).
- **Fast on a phone.** No client-side data fetching except search suggestions, no photos, no third-party scripts, no analytics. One cookie, only for people who sign in.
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
npm test                          # 90 tests: rules, API client, server actions, components, accessibility (axe)
SMOKE_URL=http://localhost:3000 npm run smoke     # reads every page of a running site against the demo data
```

Contrast, labels, headings and sideways scrolling were measured with axe in a browser on 24 pages at 320, 768 and 1280 pixels wide on 25 December 2026, with no findings. That check is not part of the commands above; repeat it after changing colours or layout.

The smoke script reads pages only; it never sends a booking request. It also checks that no internal field names appear in public pages.

## What is not done

- **No phone verification by SMS or a CAPTCHA** (they need a provider account). Requests are unverified; the facility confirms by phone. The API limits per address, per number and per facility, and a hidden field catches simple programs.
- **No notification to the facility or the requester** when a request is made or answered (needs an email or SMS provider): the facility sees it in its own system, and the requester checks the status page.
- **No reviews, medicine prices or ordering, distance search, maps, photos, or other languages.** The map link opens OpenStreetMap.
- Not yet run under load, and not deployed anywhere. The privacy page describes how the software behaves; it is not legal advice and has not been reviewed by a lawyer.
