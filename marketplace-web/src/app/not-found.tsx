import Link from 'next/link';

export default function NotFound() {
  return (
    <div className="narrow">
      <h1>We could not find that page</h1>
      <p>The facility may no longer be listed, or the address may be wrong.</p>
      <div className="actions">
        <Link className="btn" href="/facilities">
          Search hospitals and clinics
        </Link>
        <Link className="btn secondary" href="/">
          Go to the home page
        </Link>
      </div>
    </div>
  );
}
