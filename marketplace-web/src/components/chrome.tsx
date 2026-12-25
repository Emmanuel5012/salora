import Link from 'next/link';

const NAV = [
  { href: '/facilities', label: 'Hospitals & clinics' },
  { href: '/medicines', label: 'Medicines' },
  { href: '/services', label: 'Tests & services' },
  { href: '/booking-status', label: 'Check a request' },
  { href: '/account', label: 'My account' },
];

export function SiteHeader() {
  return (
    <header className="site-header">
      <div className="wrap">
        <Link href="/" className="brand">
          Salora<small>Health directory, Nigeria</small>
        </Link>
        <nav className="nav" aria-label="Main">
          {NAV.map((n) => (
            <Link key={n.href} href={n.href}>
              {n.label}
            </Link>
          ))}
        </nav>
      </div>
    </header>
  );
}

export function SiteFooter() {
  return (
    <footer className="site-footer">
      <div className="wrap">
        <p>
          <strong>In an emergency, do not use this website.</strong> Call <a href="tel:112">112</a> or go to the nearest emergency department.
        </p>
        <p>This directory lists facilities that have chosen to appear here. It does not give medical advice, and a booking request is not a confirmed appointment.</p>
        <nav aria-label="About this site">
          <Link href="/about">How this site works</Link>
          <Link href="/privacy">Privacy</Link>
        </nav>
      </div>
    </footer>
  );
}

export function EmergencyNotice() {
  return (
    <p className="emergency" role="note">
      In an emergency call <a href="tel:112">112</a> or go straight to the nearest emergency department. Do not use online requests for emergencies.
    </p>
  );
}
