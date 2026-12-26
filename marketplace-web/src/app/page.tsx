import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { FacilityCard } from '@/components/facility';
import { HeroArt } from '@/components/hero-art';
import { Icon, type IconName } from '@/components/icon';
import { SearchBox } from '@/components/search-box';
import { featuredFacilities, getMeta } from '@/lib/api';
import type { FacilityCard as Card, Meta } from '@/lib/types';

export const dynamic = 'force-dynamic';

const SERVICES: { href: string; icon: IconName; title: string; what: string; go: string; tint?: string; wide?: string }[] = [
  { href: '/facilities', icon: 'hospital', title: 'Hospitals and clinics', what: 'Compare services, opening hours, insurance and starting prices, then book or call.', go: 'Find a hospital', wide: 'lead-card' },
  { href: '/doctors', icon: 'doctor', title: 'Find a doctor', what: 'Search by name or specialty and see where each doctor works.', go: 'Find a doctor', wide: 'lead-card violet' },
  { href: '/medicines', icon: 'pill', title: 'Pharmacies and medicines', what: 'See which pharmacies report having a medicine.', go: 'Find a medicine', tint: 'violet' },
  { href: '/facilities?type=laboratory', icon: 'flask', title: 'Laboratories', what: 'Find a laboratory for blood and other tests.', go: 'Find a laboratory', tint: 'amber' },
  { href: '/services?category=imaging', icon: 'scan', title: 'Diagnostic centres and scans', what: 'X-ray, ultrasound and other scans, and how to prepare.', go: 'Find a scan', tint: 'amber' },
  { href: '/care/ambulance', icon: 'ambulance', title: 'Ambulance services', what: 'Who lists an ambulance, and what to do in an emergency.', go: 'See ambulance help' },
  { href: '/care/home-care', icon: 'home', title: 'Home healthcare', what: 'Nursing, tests and care offered at your home.', go: 'See home care', tint: 'teal' },
  { href: '/care/telemedicine', icon: 'video', title: 'Telemedicine', what: 'Places that offer care by phone or video.', go: 'See remote care', tint: 'teal' },
  { href: '/care/packages', icon: 'clipboard', title: 'Health packages', what: 'Check-ups and bundles offered by hospitals and labs.', go: 'See packages' },
  { href: '/insurance', icon: 'shield', title: 'Insurance providers', what: 'Find who accepts your health insurance.', go: 'Check your insurance', tint: 'violet' },
];

const POPULAR = [
  ['General consultation', '/services?q=consultation'],
  ['Blood tests', '/services?q=blood'],
  ['X-ray', '/services?q=x-ray'],
  ['Antenatal care', '/services?category=maternity'],
  ['Dental care', '/facilities?type=dental'],
] as const;

async function quietly<T>(ask: () => Promise<T>, otherwise: T): Promise<T> {
  try {
    return await ask();
  } catch {
    return otherwise;
  }
}

export default async function Home() {
  const [meta, featured] = await Promise.all([quietly<Meta | null>(getMeta, null), quietly<Card[]>(featuredFacilities, [])]);
  return (
    <div className="home">
      <div className="emergency-strip">
        <div className="wrap">
          <EmergencyNotice />
        </div>
      </div>
      <section className="hero" aria-labelledby="hero-title">
        <div className="wrap">
          <div className="hero-top">
            <div>
              <h1 id="hero-title">Find the right healthcare, wherever you are.</h1>
              <p className="lead">Discover trusted hospitals, doctors, pharmacies, laboratories and healthcare services across Nigeria.</p>
            </div>
            <HeroArt />
          </div>
          <SearchBox states={meta?.states ?? []} />
          <ul className="chips" aria-label="Popular searches">
            {POPULAR.map(([label, href]) => (
              <li key={href}>
                <Link className="chip" href={href} prefetch={false}>
                  {label}
                </Link>
              </li>
            ))}
          </ul>
        </div>
      </section>

      <div className="wrap">
        <div className="section-head">
          <div>
            <h2>What do you need today?</h2>
            <p>Searching is free, and you do not need an account.</p>
          </div>
        </div>
        <ul className="services">
          {SERVICES.map((s) => (
            <li key={s.href} className={s.wide ? 'wide' : undefined}>
              <Link className={s.wide ? `service-card ${s.wide}` : 'service-card'} href={s.href} prefetch={false}>
                <span className={s.tint ? `mark ${s.tint}` : 'mark'}>
                  <Icon name={s.icon} />
                </span>
                <strong>{s.title}</strong>
                <span className="what">{s.what}</span>
                <span className="go">
                  {s.go}
                  <Icon name="right" />
                </span>
              </Link>
            </li>
          ))}
        </ul>

        {featured.length > 0 && (
          <section aria-labelledby="featured">
            <div className="section-head">
              <div>
                <h2 id="featured">Verified listings</h2>
                <p>Details checked by the Salora team.</p>
              </div>
              <Link className="link-button" href="/facilities?verified=1">
                See all verified listings
                <Icon name="right" />
              </Link>
            </div>
            <ul className={featured.length > 1 ? 'cards grid' : 'cards'}>
              {featured.map((f) => (
                <FacilityCard key={f.slug} f={f} as="h3" />
              ))}
            </ul>
          </section>
        )}

        <section aria-labelledby="how">
          <div className="section-head">
            <h2 id="how">How booking works</h2>
          </div>
          <ol className="steps">
            <li>
              <h3>Find a place</h3>
              <p>Search by name, service, medicine or area, and compare what each place offers.</p>
            </li>
            <li>
              <h3>Ask for a visit</h3>
              <p>Send a request without an account, or pick a free time where the hospital offers them.</p>
            </li>
            <li>
              <h3>The hospital confirms</h3>
              <p>They call you or confirm online. You can check the answer here at any time.</p>
            </li>
          </ol>
        </section>

        <section className="trust" aria-labelledby="trust">
          <div>
            <h2 id="trust">Clear about what we know</h2>
            <p>
              Healthcare is personal, so we show what a place has told us and mark what we have checked. <Link href="/about">How this site works</Link>
            </p>
          </div>
          <ul>
            <Point icon="verified" title="Verified means checked">
              The mark appears only on listings our team has checked.
            </Point>
            <Point icon="wallet" title="Prices are starting prices">
              Places list them. They confirm the actual price with you.
            </Point>
            <Point icon="pill" title="Medicine stock has a time on it">
              You see when a pharmacy last reported it. Call before you travel.
            </Point>
            <Point icon="user" title="Your details stay private">
              Only the place you ask sees your request. No adverts, no tracking.
            </Point>
          </ul>
        </section>

        {meta && (
          <section aria-labelledby="states">
            <div className="section-head">
              <h2 id="states">Browse by state</h2>
            </div>
            <ul className="statelist">
              {meta.states.map((s) => (
                <li key={s}>
                  <Link href={`/facilities?state=${encodeURIComponent(s)}`} prefetch={false}>
                    {s}
                  </Link>
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </div>
  );
}

function Point({ icon, title, children }: { icon: IconName; title: string; children: string }) {
  return (
    <li>
      <Icon name={icon} />
      <div>
        <h3>{title}</h3>
        <p>{children}</p>
      </div>
    </li>
  );
}
