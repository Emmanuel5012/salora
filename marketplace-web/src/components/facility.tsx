import Link from 'next/link';
import { categoryLabel, formatNaira, prettyPhone, telHref, turnaround, typeLabel } from '@/lib/format';
import type { FacilityCard as Card, ServiceItem } from '@/lib/types';

export function Badges({ f }: { f: Pick<Card, 'verified' | 'emergency_services' | 'facility_type'> }) {
  return (
    <ul className="badges" aria-label="About this facility" style={{ listStyle: 'none', padding: 0 }}>
      <li className="badge">{typeLabel(f.facility_type)}</li>
      {f.verified && (
        <li className="badge good" title="The marketplace team has checked this listing">
          Verified listing
        </li>
      )}
      {f.emergency_services && <li className="badge warn">Emergency services</li>}
    </ul>
  );
}

export function FacilityCard({ f }: { f: Card }) {
  return (
    <li className="card">
      <h2>
        <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link>
      </h2>
      <p className="meta">
        {f.city}, {f.state}
        {f.lga ? ` · ${f.lga}` : ''}
      </p>
      <Badges f={f} />
      {f.summary && <p>{f.summary}</p>}
      {f.insurers_accepted.length > 0 && <p className="meta">Insurance: {f.insurers_accepted.join(', ')}</p>}
      <div className="actions">
        <Link className="btn secondary" href={`/facilities/${f.slug}`}>
          View details
        </Link>
        {f.online_booking && (
          <Link className="btn" href={`/facilities/${f.slug}/book-time`}>
            Book a time
          </Link>
        )}
        {f.online_booking ? null : f.accepts_booking_requests ? (
          <Link className="btn" href={`/facilities/${f.slug}/book`}>
            Request a booking
          </Link>
        ) : f.phone ? (
          <a className="btn" href={telHref(f.phone)}>
            Call {prettyPhone(f.phone)}
          </a>
        ) : null}
      </div>
    </li>
  );
}

export function ServiceLine({ s, slug, bookable, online = false }: { s: ServiceItem; slug: string; bookable: boolean; online?: boolean }) {
  const eta = turnaround(s.turnaround_hours);
  return (
    <div className="service">
      <header>
        <h3>{s.name}</h3>
        {s.price_from_minor !== null && <span className="price">from {formatNaira(s.price_from_minor)}</span>}
      </header>
      <p className="meta">{categoryLabel(s.category)}{eta ? ` · ${eta}` : ''}</p>
      {s.description && <p>{s.description}</p>}
      {s.prep_instructions && (
        <p>
          <strong>Before you come: </strong>
          {s.prep_instructions}
        </p>
      )}
      {online ? (
        <Link className="btn secondary" href={`/facilities/${slug}/book-time?service=${s.id}`}>
          Book a time{s.online_price_minor ? ` · ${formatNaira(s.online_price_minor)}` : ''}
        </Link>
      ) : bookable && (
        <Link className="btn secondary" href={`/facilities/${slug}/book?service=${s.id}`}>
          Request this
        </Link>
      )}
    </div>
  );
}
