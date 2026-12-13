import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { StateSelect } from '@/components/filters';
import { getMeta } from '@/lib/api';
import { typeLabel } from '@/lib/format';
import type { Meta } from '@/lib/types';

export const dynamic = 'force-dynamic';

async function loadMeta(): Promise<Meta | null> {
  try {
    return await getMeta();
  } catch {
    return null;
  }
}

export default async function Home() {
  const meta = await loadMeta();
  return (
    <div className="wrap">
      <EmergencyNotice />
      <section className="hero" aria-labelledby="hero-title">
        <h1 id="hero-title">Find care across Nigeria</h1>
        <p>Search hospitals, clinics, pharmacies and laboratories, see what they offer, and send a booking request. Free to use. No account needed.</p>
        <form action="/facilities" method="get" className="searchbar" aria-label="Find a hospital or clinic">
          <div className="field" style={{ margin: 0 }}>
            <label htmlFor="q">What are you looking for?</label>
            <input id="q" type="search" name="q" maxLength={80} placeholder="A hospital, a service, an area" />
          </div>
          {meta ? <StateSelect states={meta.states} /> : <div />}
          <button className="btn" type="submit">
            Search
          </button>
        </form>
      </section>

      <div className="tiles">
        <Link className="tile" href="/facilities">
          <strong>Hospitals and clinics</strong>
          <span>Browse by state, service or insurance, and see opening hours and contact details.</span>
        </Link>
        <Link className="tile" href="/medicines">
          <strong>Find a medicine</strong>
          <span>See which pharmacies report having it. Always call to confirm before you travel.</span>
        </Link>
        <Link className="tile" href="/services">
          <strong>Tests and scans</strong>
          <span>Find a laboratory or imaging centre and see what to do before your visit.</span>
        </Link>
        <Link className="tile" href="/booking-status">
          <strong>Check a request</strong>
          <span>Already asked for a booking? See whether the facility has answered.</span>
        </Link>
      </div>

      {meta && (
        <>
          <h2>Kinds of facility</h2>
          <ul className="badges" style={{ listStyle: 'none', padding: 0 }}>
            {meta.facility_types.map((t) => (
              <li key={t}>
                <Link className="badge" href={`/facilities?type=${t}`}>
                  {typeLabel(t)}
                </Link>
              </li>
            ))}
          </ul>
          <details className="states">
            <summary>Browse by state</summary>
            <ul className="statelist">
              {meta.states.map((s) => (
                <li key={s}>
                  <Link href={`/facilities?state=${encodeURIComponent(s)}`}>{s}</Link>
                </li>
              ))}
            </ul>
          </details>
        </>
      )}

      <div className="notice" role="note">
        Facilities are listed because they asked to be. Check details by phone before you travel. A booking request is not a confirmed appointment.
      </div>
    </div>
  );
}
