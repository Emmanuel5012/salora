import Link from 'next/link';
import { categoryLabel, formatNaira, hoursToday, prettyPhone, telHref, turnaround, typeLabel } from '@/lib/format';
import type { DoctorHit, FacilityCard as Card, ListedAt, ProviderItem, ServiceItem } from '@/lib/types';
import { Icon, Mark, PersonMark, typeIcon } from './icon';
import { SaveButton } from './save-button';

/** "Verified" appears only when the API says so. Anything else is said to be unchecked, never left to be assumed. */
export function VerifiedBadge({ verified }: { verified: boolean }) {
  return verified ? (
    <li className="badge good" title="The Salora team has checked this listing">
      <Icon name="verified" />
      Verified listing
    </li>
  ) : (
    <li className="badge" title="The Salora team has not checked these details yet">
      Not verified yet
    </li>
  );
}

export function Badges({ f }: { f: Pick<Card, 'verified' | 'emergency_services' | 'facility_type'> }) {
  return (
    <ul className="badges" aria-label="About this facility">
      <VerifiedBadge verified={f.verified} />
      <li className="badge type">
        <Icon name={typeIcon(f.facility_type)} />
        {typeLabel(f.facility_type)}
      </li>
      {f.emergency_services && (
        <li className="badge warn">
          <Icon name="alert" />
          Emergency services
        </li>
      )}
    </ul>
  );
}

export function FacilityCard({ f, as: Heading = 'h2' }: { f: Card; as?: 'h2' | 'h3' }) {
  const today = f.verified ? hoursToday(f.opening_hours) : null;        // hours nobody has checked are left to the facility's own page
  const names = f.service_names ?? [];
  const more = (f.service_count ?? names.length) - names.length;
  return (
    <li className="card provider">
      <div>
        <div className="card-top">
          <Mark name={f.display_name} type={f.facility_type} />
          <div>
            <Heading>
              <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link>
            </Heading>
            <p className="meta">{[...new Set([f.lga, f.city, f.state].filter(Boolean))].join(', ')}</p>
          </div>
        </div>
        <Badges f={f} />
        {f.summary && <p>{f.summary}</p>}
        {names.length > 0 && (
          <ul className="chips" aria-label="Some of its services">
            {names.map((n) => (
              <li key={n} className="chip small">
                {n}
              </li>
            ))}
            {more > 0 && <li className="chip small">and {more} more</li>}
          </ul>
        )}
        {(today || f.insurers_accepted.length > 0) && (
          <ul className="facts-line">
            {today && (
              <li>
                <Icon name="clock" />
                <span>Today: {today}</span>
              </li>
            )}
            {f.insurers_accepted.length > 0 && (
              <li>
                <Icon name="shield" />
                <span>Insurance: {f.insurers_accepted.join(', ')}</span>
              </li>
            )}
          </ul>
        )}
      </div>
      <div className="side">
        {f.consultation_from_minor != null && (
          <p>
            Consultation <span className="fee">from {formatNaira(f.consultation_from_minor)}</span>
          </p>
        )}
        <div className="actions">
          {f.online_booking ? (
            <Link className="btn" href={`/facilities/${f.slug}/book-time`}>
              Book a time
            </Link>
          ) : f.accepts_booking_requests ? (
            <Link className="btn" href={`/facilities/${f.slug}/book`}>
              Request a booking
            </Link>
          ) : f.phone ? (
            <a className="btn" href={telHref(f.phone)}>
              Call {prettyPhone(f.phone)}
            </a>
          ) : null}
          <Link className="btn secondary" href={`/facilities/${f.slug}`} aria-label={`View details of ${f.display_name}`}>
            View details
          </Link>
        </div>
      </div>
      <SaveButton place={{ slug: f.slug, name: f.display_name, type: f.facility_type, city: f.city, state: f.state }} />
    </li>
  );
}

/** Where a medicine, test or doctor was found: the name, the place, and whether the listing was checked. */
export function At({ f }: { f: Pick<ListedAt, 'slug' | 'display_name' | 'city' | 'state' | 'verified'> }) {
  return (
    <span>
      <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link>
      {f.verified && (
        <>
          {' '}
          <Icon name="verified" className="tick" />
          <span className="sr-only">(verified listing)</span>
        </>
      )}
      , {f.city}, {f.state}
    </span>
  );
}

/** How to book at a place: a set time where it offers them, otherwise a request, otherwise its page (which has the phone number). */
export function BookLink({ f, query = '', className = 'btn' }: { f: ListedAt; query?: string; className?: string }) {
  if (f.online_booking)
    return (
      <Link className={className} href={`/facilities/${f.slug}/book-time${query}`}>
        Book a time
      </Link>
    );
  return f.accepts_booking_requests ? (
    <Link className={className} href={`/facilities/${f.slug}/book${query}`}>
      Request a booking
    </Link>
  ) : (
    <Link className={className} href={`/facilities/${f.slug}`}>
      See how to reach them
    </Link>
  );
}

export const doctorName = (d: Pick<ProviderItem, 'title' | 'full_name'>) => [d.title, d.full_name].filter(Boolean).join(' ');

export function DoctorCard({ doctor: d, facility: f, as: Heading = 'h2', here = false }: DoctorHit & { as?: 'h2' | 'h3'; here?: boolean }) {
  return (
    <li className="card provider">
      <div>
        <div className="card-top">
          <PersonMark name={d.full_name} />
          <div>
            <Heading>
              <Link href={`/facilities/${f.slug}/doctors/${d.id}`}>{doctorName(d)}</Link>
            </Heading>
            {d.specialty && <p className="meta">{d.specialty}</p>}
          </div>
        </div>
        <ul className="facts-line">
          {!here && (
            <li>
              <Icon name="hospital" />
              <At f={f} />
            </li>
          )}
          {!!d.years_experience && (
            <li>
              <Icon name="clipboard" />
              <span>{d.years_experience} years&rsquo; experience</span>
            </li>
          )}
          {!!d.languages?.length && (
            <li>
              <Icon name="globe" />
              <span>Speaks {d.languages.join(', ')}</span>
            </li>
          )}
        </ul>
      </div>
      <div className="side">
        <div className="actions">
          <BookLink f={f} query={f.online_booking ? '' : `?provider=${d.id}`} />
          <Link className="btn secondary" href={`/facilities/${f.slug}/doctors/${d.id}`} aria-label={`View profile of ${doctorName(d)}`}>
            View profile
          </Link>
        </div>
      </div>
    </li>
  );
}

/** At the top of a booking: which place this is, so nobody books at the wrong one. */
export function VisitTo({ f }: { f: Pick<Card, 'display_name' | 'facility_type' | 'city' | 'state' | 'verified'> & { address_line?: string | null } }) {
  return (
    <div className="panel visit-to">
      <Mark name={f.display_name} type={f.facility_type} />
      <div>
        <strong>{f.display_name}</strong>
        <p className="meta">{[f.address_line, f.city, f.state].filter(Boolean).join(', ')}</p>
        <ul className="badges">
          <VerifiedBadge verified={f.verified} />
        </ul>
      </div>
    </div>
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
        <Link className="link-button" href={`/facilities/${slug}/book-time?service=${s.id}`} aria-label={`Book a time for ${s.name}`}>
          Book a time{s.online_price_minor ? ` · ${formatNaira(s.online_price_minor)}` : ''}
          <Icon name="right" />
        </Link>
      ) : bookable && (
        <Link className="link-button" href={`/facilities/${slug}/book?service=${s.id}`}>
          Request this
          <Icon name="right" />
        </Link>
      )}
    </div>
  );
}
