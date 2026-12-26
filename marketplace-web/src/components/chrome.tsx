import { useId } from 'react';
import Link from 'next/link';
import { Icon } from './icon';
import { SiteNav } from './site-nav';

function Logo() {
  const id = useId(); // the logo is on a page twice
  return (
    <svg viewBox="0 0 40 40" aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id={id} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#5b5bea" />
          <stop offset="1" stopColor="#7a55d8" />
        </linearGradient>
      </defs>
      <path d="M20 1.500c10.800 0 18.500 7.700 18.500 18.500S30.800 38.500 20 38.500H6A4.500 4.500 0 0 1 1.500 34V20C1.500 9.200 9.200 1.500 20 1.500Z" fill={`url(#${id})`} />
      <path d="M20 11.500v17M11.500 20h17" stroke="#fff" strokeWidth="5" strokeLinecap="round" />
    </svg>
  );
}

export function SiteHeader() {
  return (
    <header className="site-header">
      <div className="wrap">
        <Link href="/" className="brand" aria-label="Salora, home">
          <Logo />
          Salora
        </Link>
        <a className="sos" href="tel:112">
          <Icon name="phone" />
          <span className="sos-word">Emergency</span> 112
        </a>
        <SiteNav />
      </div>
    </header>
  );
}

const FOOTER = [
  { title: 'Find care', links: [['/facilities', 'Hospitals and clinics'], ['/doctors', 'Doctors'], ['/medicines', 'Medicines'], ['/services', 'Tests and services'], ['/insurance', 'Insurance']] },
  { title: 'For patients', links: [['/account', 'My account'], ['/booking-status', 'Check a request'], ['/saved', 'Saved']] },
  { title: 'About Salora', links: [['/about', 'How this site works'], ['/privacy', 'Privacy']] },
] as const;

export function SiteFooter() {
  return (
    <footer className="site-footer">
      <div className="wrap">
        <div className="foot-cols">
          <div>
            <Link href="/" className="brand" aria-label="Salora, home">
              <Logo />
              Salora
            </Link>
            <p>Find hospitals, doctors, pharmacies and laboratories across Nigeria.</p>
          </div>
          {FOOTER.map((c) => (
            <nav key={c.title} aria-label={c.title}>
              <h2>{c.title}</h2>
              <ul>
                {c.links.map(([href, label]) => (
                  <li key={href}>
                    <Link href={href} prefetch={false}>
                      {label}
                    </Link>
                  </li>
                ))}
              </ul>
            </nav>
          ))}
        </div>
        <div className="foot-note">
          <p className="foot-alert">
            <Icon name="alert" />
            <span>
              <strong>In an emergency, do not use this website.</strong> Call <a href="tel:112">112</a> or go to the nearest emergency department.
            </span>
          </p>
          <p>Salora lists places that have chosen to appear here. It does not give medical advice, and a booking request is not a confirmed appointment.</p>
        </div>
      </div>
    </footer>
  );
}

export function EmergencyNotice() {
  return (
    <div className="emergency" role="note">
      <Icon name="alert" />
      <span>
        In an emergency, call <a href="tel:112">112</a> or go to the nearest emergency department. Do not use online booking for emergencies.
      </span>
    </div>
  );
}
