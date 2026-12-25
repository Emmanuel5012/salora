// A quick check of a RUNNING site against an API that has the demo data (php artisan salora:seed-demo).
//   SMOKE_URL=http://localhost:3010 node scripts/smoke.mjs
// It reads pages only; it never sends a booking request.
const base = (process.env.SMOKE_URL ?? 'http://localhost:3000').replace(/\/+$/, '');

const checks = [
  ['/', 200, ['Find the right healthcare, wherever you are.', 'Browse by state', 'Lagos', 'Telemedicine', 'Verified listings', 'call <a href="tel:112">112</a>']],
  ['/facilities', 200, ['DEMO Main Hospital', 'DEMO Riverside Clinic', '2 facilities found']],
  ['/facilities?state=Rivers', 200, ['DEMO Riverside Clinic', '1 facility found']],
  ['/facilities?verified=1', 200, ['DEMO Main Hospital', '1 facility found']],
  ['/facilities?bookable=1&insurer=DEMO%20Health%20Insurance', 200, ['DEMO Main Hospital', '1 facility found', 'Insurance: DEMO Health Insurance']],
  ['/facilities?q=zzzzzz-nothing', 200, ['Nothing found']],
  ['/facilities?state=Narnia', 200, ['2 facilities found']],            // an unknown state is ignored, never sent to the API
  ['/facilities/demo-main-hospital', 200, ['Verified listing', 'DEMO Full blood count', 'from ₦3,500', 'Opening hours', 'Request a booking', 'application/ld+json']],
  ['/search?q=demo', 200, ['DEMO Main Hospital', 'Dr Demo Doctor (invented)', 'DEMO Full blood count', 'DEMO Paracetamol 500 mg']],
  ['/search?q=zzzzzz-nothing', 200, ['Nothing found']],
  ['/search?q=blood&kind=tests', 307, []],                              // one kind of thing goes to its own page
  ['/suggest?q=demo', 200, ['DEMO Main Hospital', '/doctors?q=', 'DEMO Paracetamol 500 mg']],
  ['/suggest?q=d', 200, ['"suggestions":[]']],
  ['/doctors', 200, ['1 doctor found', 'General medicine', 'Book a time']],
  ['/doctors?q=zzzzzz', 200, ['No doctor found']],
  ['/facilities/demo-main-hospital/doctors/not-a-doctor', 404, ['We could not find that page']],
  ['/facilities/no-such-place', 404, ['We could not find that page']],
  ['/facilities/demo-main-hospital/book', 200, ['Request a booking at DEMO Main Hospital', 'Do not write medical details here']],
  ['/facilities/demo-main-hospital/book-time', 200, ['Book a time at DEMO Main Hospital', 'Create an account']],
  ['/account/register', 200, ['Create an account', 'Date of birth']],
  ['/account/sign-in', 200, ['Sign in', 'Password']],
  ['/account', 307, []],                                               // nobody is signed in: off to the sign-in page
  ['/account/lab-results', 307, []],
  ['/medicines?q=paracetamol', 200, ['DEMO Paracetamol 500 mg', 'Reported in stock', 'Call the pharmacy to confirm']],
  ['/medicines?q=morphine', 200, ['No pharmacy has reported this medicine']],   // a controlled medicine is never listed
  ['/services?q=blood', 200, ['DEMO Full blood count', 'Before you come']],
  ['/services?q=demo&max_price=5000&sort=price', 200, ['DEMO Clinic consultation', 'DEMO Full blood count', '3 results', 'Up to ₦5,000']],
  ['/care/ambulance', 200, ['Salora cannot send an ambulance', 'No facility lists this yet']],
  ['/care/telemedicine', 200, ['does not have its own video visits yet']],
  ['/care/nothing', 404, []],
  ['/insurance', 200, ['DEMO Health Insurance']],
  ['/saved', 200, ['kept only in this browser']],
  ['/booking-status', 200, ['Check a booking request']],
  ['/privacy', 200, ['Privacy notice', 'When you send a booking request']],
  ['/about', 200, ['How this site works']],
  ['/robots.txt', 200, ['Disallow: /booking-status', 'Sitemap:']],
  ['/sitemap.xml', 200, ['/facilities/demo-main-hospital']],
];

let failed = 0;
for (const [path, status, needles] of checks) {
  const res = await fetch(base + path, { redirect: 'manual' });
  const body = (await res.text()).replace(/<!-- -->/g, '');           // React puts invisible separators between text pieces
  const missing = needles.filter((n) => !body.includes(n));
  const ok = res.status === status && missing.length === 0;
  if (!ok) failed++;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${res.status} ${path}${missing.length ? `  missing: ${missing.join(' | ')}` : ''}`);
}

// What must never be in any public page: internal ids and the private fields of a listing.
for (const path of ['/facilities', '/facilities/demo-main-hospital', '/doctors', '/search?q=demo', '/suggest?q=demo']) {
  const body = (await (await fetch(base + path)).text()).replace(/<!-- -->/g, '');
  for (const forbidden of ['organization_id', 'facility_id', 'licence_number', 'consent_recorded', 'phone_hash']) {
    if (body.includes(forbidden)) {
      failed++;
      console.log(`FAIL ${path} contains "${forbidden}"`);
    }
  }
}

console.log(failed === 0 ? '\nAll checks passed.' : `\n${failed} check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
