# Marketplace Architecture

Scope: a public directory of Nigerian healthcare providers (hospitals, clinics, pharmacies, laboratories, diagnostic and dental centres) where members of the public can search and ask for a booking. **Nigeria only**: the 36 states and the FCT, Nigerian mobile numbers, Naira.

Status: the backend API is built (Phase 8) and the public website is built (`marketplace-web/`, Next.js; see its README). There is no public mobile app. The website has been tested and run against the demo data on a development machine; it has not been deployed or load-tested.

## Principles

1. **The public surface is separate from the hospital system.** The public API (`/api/v1/public/*`) has no authentication and no tenant context. It reads only the four `marketplace_*`/`booking_requests` tables. It never reads `facilities`, `patients`, clinical, lab, pharmacy or billing tables, so adding a column to any of those cannot leak into it.
2. **Allow-lists, not models.** Every public response is built from an explicit list of fields. Internal ids (`organization_id`, `facility_id`) are never emitted; a listing is addressed by its slug. A test inspects the exact key set of each response and scans the body for known internal values.
3. **Opt-in and reviewed.** A facility drafts its listing, submits it, and the **platform** approves, rejects, suspends or verifies it. A facility cannot approve itself. Renaming an approved listing sends it back to review.
4. **No patient data, ever.** A booking is a *request*: it creates no patient and no appointment. Staff decide and then work in the normal patient and scheduling flow.
5. **Data minimisation.** Requester name, phone and note are encrypted; the phone has a blind index for per-number limits and lookups; unanswered requests expire after 14 days; personal details of closed requests are erased after 90 days (`marketplace:maintain-requests`, scheduled daily). The form tells people not to put medical details in the note and not to use it in an emergency.
6. **Doctors are listed by the facility, with consent.** A provider card needs `consent_recorded`. Licence numbers are never published (only the licensing body, e.g. MDCN).

## Visibility rule

A listing is public only when all of these hold: `status = published`, the organization is active, and the organization still holds the `marketplace` module (not expired). Losing the module or being suspended hides the listing without anyone touching it.

## Endpoints

Public (rate limited per IP): `GET /public/meta`, `GET /public/facilities` (filters: `q`, `state`, `lga`, `city`, `type`, `service_category`, `emergency`, `verified`, `insurer`, `bookable`; `page`, `per_page` up to 20), `GET /public/facilities/{slug}`, `GET /public/doctors`, `GET /public/insurers`, `GET /public/suggest`, `POST /public/facilities/{slug}/booking-requests`, `POST /public/booking-requests/lookup` (POST so the phone number never appears in a URL).

Facility (permission `marketplace.manage`, module `marketplace`): edit the profile, add services and doctors, submit or withdraw, list and answer booking requests. Platform (`platform.marketplace.manage`): list and review listings.

## Abuse controls (and their limits)

- Rate limits: 60 requests per minute per IP on the public group; 5 per hour and 2 per minute per IP on booking and lookup.
- At most 3 requests per phone number per facility per 24 hours.
- A hidden honeypot field, consent required, a 60-day booking window, Nigerian mobile format only.
- **Not done:** phone verification by SMS/OTP and CAPTCHA, because they need a provider account. Requests are therefore *unverified*: facility staff confirm by calling the number. Limits are per IP behind whatever proxy sets the trusted client address; configure trusted proxies in deployment.

## Not built (decisions needed or vendors required)

Reviews and ratings (need moderation rules), medicine availability, lab-test booking and teleconsultation (Phase 9), notifications to the facility or requester (needs an SMS/email provider), photos and logo upload, geographic distance search, multi-language content, SEO pages (belongs in the Next.js site).

## Phase 9: services built, and what was deliberately not

**Built**
- **Medicine availability.** A pharmacy opts in per formulary medicine (`marketplace.manage`). A scheduled job (`marketplace:refresh-availability`, hourly, also run when a medicine is listed) copies a coarse status from the stock ledger into `marketplace_medicines`: `in_stock` (unexpired stock above the reorder level at the facility's active locations), `low`, `out`. The public API reads only the copy, so it never touches inventory tables, and it never shows quantities, batches or prices. Each row carries `as_of`; the response says availability may be out of date and to call the pharmacy. Controlled medicines cannot be listed. Prescription-only medicines show `requires_prescription`.
- **Service and test discovery.** `GET /public/services` finds a test, scan or other service across listed facilities (by name and/or category, state, city); services can carry preparation instructions and a turnaround time. **Booking a lab test** is a normal booking request that names the `service_id`; the lab staff confirm by phone like any other request.

**Contracts only (nothing implements them, no routes)**
- `TeleconsultationProvider`: needs a video vendor and clinical governance for remote care (consent, recording, prescribing rules).
- `AmbulanceDispatchProvider`: needs a licensed operator, mapping and an agreed liability model. The marketplace intentionally has no ambulance button; the booking form tells people not to use it in an emergency.

**Not built:** home sample collection (needs an operations and safety design), medicine prices and online ordering, reservations of stock, reviews.

## The website (`marketplace-web/`)

A Next.js site that renders the public API on the server. Pages: home, one search over everything, hospitals and clinics, a facility listing, doctors and a doctor's page, the booking request form and its confirmation, medicine search, test and service search, insurers, saved places, request status, privacy notice and how-it-works. Ambulance, home care, telemedicine and health packages each have a page that shows only services facilities list under that name, and says plainly that Salora does not provide them. Details, run instructions and limits are in `marketplace-web/README.md`.

- **It adds no new data access.** It calls only the public endpoints above. The seed command `salora:seed-demo` now publishes two DEMO listings (a verified hospital with services, a consenting doctor and two medicines whose availability is copied from the stock ledger, and an unverified clinic) so the site can be seen working, and an invented patient who can sign in (appointments, a prescription, a bill and a released result).
- **Rate limits and the visitor's address.** The API limits per client address. A website server that calls the API would otherwise be one address for every visitor. The site passes on the visitor's address (from the end of `X-Forwarded-For`, counting only its own trusted proxies: `TRUSTED_PROXY_HOPS`), and the API must list the website server in `TRUSTED_PROXIES`. If this is not configured, all visitors share one allowance (5 booking requests an hour in total) and the site will tell people to wait. Searches are not cached, so each visitor's searches count against their own allowance; listing pages are cached for two minutes.
- **Only what is known.** A listing the platform has not checked says "Not verified yet" and its opening hours are not repeated in search results. A doctor's details are the facility's own statement and the page says so. There are no ratings, distances or photos, because no such data exists.
- **No tracking.** One cookie, only after a patient signs in; saved places stay in the visitor's own browser; no analytics, no third-party scripts or fonts.
- **Emergency wording** appears in the footer of every page (112), and at the top of the home, hospital, test and booking pages, and the form says it is not for emergencies and not to include medical details.

## Booking a set time (patient accounts)

1. The hospital turns on online booking. Free times come from its own schedules; nothing is copied to the marketplace.
2. A signed-in patient picks a time, which is held at once so nobody else can take it. If the service has an online price and the platform has set the hospital's payment account, the patient has 30 minutes to pay; otherwise the booking goes straight to the hospital.
3. Reception or the listing manager confirms or declines. A declined, cancelled or expired booking gives the time back and marks anything paid as owed to the patient.
4. Reception says which patient it is (suggested records, a patient number, or a new record). That creates the appointment.

Requests without an account (`booking-requests`) still work as before. Hospitals hosted elsewhere do not offer set times. Endpoints: API_DOCUMENTATION.md, "Patient accounts, online booking and records".
