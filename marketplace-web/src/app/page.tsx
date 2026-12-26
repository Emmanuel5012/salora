import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { FacilityCard } from '@/components/facility';
import { Clip } from '@/components/clip';
import { BookingArt, HeroArt } from '@/components/hero-art';
import { Icon, type IconName } from '@/components/icon';
import { Photo } from '@/components/photo';
import { SearchBox } from '@/components/search-box';
import { featuredFacilities, getMeta } from '@/lib/api';
import type { PhotoName } from '@/lib/photos';
import type { FacilityCard as Card, Meta } from '@/lib/types';

export const dynamic = 'force-dynamic';

/** What most people come for, then the other kinds of care. */
const MAIN: { href: string; icon: IconName; photo: PhotoName; title: string; what: string; tint?: string }[] = [
  { href: '/facilities', icon: 'hospital', photo: 'reception', title: 'Hospitals and clinics', what: 'Compare services, hours, insurance and starting prices' },
  { href: '/doctors', icon: 'doctor', photo: 'doctor', title: 'Doctors', what: 'Search by name or specialty and see where they work', tint: 'teal' },
  { href: '/medicines', icon: 'pill', photo: 'pharmacy', title: 'Medicines', what: 'See which pharmacies report having what you need', tint: 'violet' },
  { href: '/services', icon: 'flask', photo: 'laboratory', title: 'Tests and scans', what: 'Find who offers a test, from what price, and how to prepare', tint: 'amber' },
];
const OTHER: { href: string; icon: IconName; title: string; what: string }[] = [
  { href: '/facilities?type=laboratory', icon: 'flask', title: 'Laboratories', what: 'Blood and other tests' },
  { href: '/services?category=imaging', icon: 'scan', title: 'Diagnostic centres', what: 'X-ray, ultrasound and other scans' },
  { href: '/care/home-care', icon: 'home', title: 'Home healthcare', what: 'Nursing and tests at your home' },
  { href: '/care/telemedicine', icon: 'video', title: 'Telemedicine', what: 'Care by phone or video' },
  { href: '/care/packages', icon: 'clipboard', title: 'Health packages', what: 'Check-ups at one price' },
  { href: '/insurance', icon: 'shield', title: 'Insurance providers', what: 'Who accepts your insurance' },
  { href: '/care/ambulance', icon: 'ambulance', title: 'Ambulance services', what: 'Who lists one, and what to do first' },
  { href: '/facilities?type=pharmacy', icon: 'pill', title: 'Pharmacies', what: 'Browse them by state' },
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
        </div>
      </section>

      <div className="wrap">
        <div className="popular">
          <h2 id="popular">Popular searches</h2>
          <ul className="chips" aria-labelledby="popular">
            {POPULAR.map(([label, href]) => (
              <li key={href}>
                <Link className="chip" href={href} prefetch={false}>
                  {label}
                </Link>
              </li>
            ))}
          </ul>
        </div>
        <EmergencyNotice />

        <div className="section-head">
          <div>
            <h2>What do you need today?</h2>
            <p>Searching is free, and you do not need an account.</p>
          </div>
        </div>
        <ul className="tiles">
          {MAIN.map((s) => (
            <li key={s.href}>
              <Link className={s.tint ? `tile ${s.tint}` : 'tile'} href={s.href} prefetch={false}>
                <span className="frame">
                  <Photo name={s.photo} sizes="(min-width: 64rem) 18rem, 46vw" travels />
                </span>
                <Icon name={s.icon} />
                <strong>{s.title}</strong>
                <span className="what">{s.what}</span>
                <span className="go" aria-hidden="true">
                  <Icon name="right" />
                </span>
              </Link>
            </li>
          ))}
        </ul>
        <ul className="rows panel">
          {OTHER.map((s) => (
            <li key={s.href}>
              <Link href={s.href} prefetch={false}>
                <Icon name={s.icon} />
                <span>
                  <strong>{s.title}</strong>
                  <small>{s.what}</small>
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

        <section className="at-home" aria-labelledby="at-home">
          <Clip name="home-care">
            <Photo name="home-care" sizes="(min-width: 56rem) 40rem, 94vw" />
          </Clip>
          <div>
            <h2 id="at-home">Care that comes to you</h2>
            <p>Some facilities offer nursing and tests at your home, or care by phone or video. You can see who lists it, and from what price.</p>
            <div className="actions">
              <Link className="btn" href="/care/home-care" prefetch={false}>
                <Icon name="home" />
                Home healthcare
              </Link>
              <Link className="btn secondary" href="/care/telemedicine" prefetch={false}>
                <Icon name="video" />
                Telemedicine
              </Link>
            </div>
          </div>
        </section>

        <section className="how" aria-labelledby="how">
          <div>
            <h2 id="how">How booking works</h2>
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
            <div className="actions">
              <Link className="btn" href="/facilities?bookable=1">
                Find a place to book
              </Link>
              <Link className="btn secondary" href="/booking-status" prefetch={false}>
                Check a request
              </Link>
            </div>
          </div>
          <BookingArt />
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
