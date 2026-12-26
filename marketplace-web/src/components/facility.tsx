import Link from 'next/link';
import type { ReactNode } from 'react';
import { categoryLabel, formatNaira, hoursToday, prettyPhone, telHref, turnaround, typeLabel } from '@/lib/format';
import type { DoctorHit, FacilityCard as Card, ListedAt, ProviderItem, ServiceItem } from '@/lib/types';
import { Icon, Mark, PersonMark, typeIcon, type IconName } from './icon';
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

/**
 * The frame of every search result: a tile, the name, what is known, and what to do next. Pressing anywhere on it opens the page behind its name.
 * The layout follows the width of the card itself, so the same card works in a list, in a grid and on a phone.
 */
export function ResultCard({ mark, head, side, extra, children }: { mark: ReactNode; head: ReactNode; side?: ReactNode; extra?: ReactNode; children?: ReactNode }) {
  return (
    <li className="card result">
      <article>
        {mark}
        <header>{head}</header>
        <div className="about">{children}</div>
        {side && <footer>{side}</footer>}
      </article>
      {extra}
    </li>
  );
}

export function FacilityCard({ f, as: Heading = 'h2' }: { f: Card; as?: 'h2' | 'h3' }) {
  const today = f.verified ? hoursToday(f.opening_hours) : null;        // hours nobody has checked are left to the facility's own page
  const names = f.service_names ?? [];
  const more = (f.service_count ?? names.length) - names.length;
  return (
    <ResultCard
      mark={<Mark name={f.display_name} type={f.facility_type} />}
      extra={<SaveButton place={{ slug: f.slug, name: f.display_name, type: f.facility_type, city: f.city, state: f.state }} />}
      head={
        <>
          <Heading>
            <Link className="card-link" href={`/facilities/${f.slug}`}>
              {f.display_name}
            </Link>
          </Heading>
          <p className="meta">{[...new Set([f.lga, f.city, f.state].filter(Boolean))].join(', ')}</p>
        </>
      }
      side={
        <>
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
        </>
      }
    >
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
    </ResultCard>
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
    <ResultCard
      mark={<PersonMark name={d.full_name} />}
      head={
        <>
          <Heading>
            <Link className="card-link" href={`/facilities/${f.slug}/doctors/${d.id}`}>
              {doctorName(d)}
            </Link>
          </Heading>
          {d.specialty && <p className="meta">{d.specialty}</p>}
        </>
      }
      side={
        <div className="actions">
          <BookLink f={f} query={f.online_booking ? '' : `?provider=${d.id}`} />
          <Link className="btn secondary" href={`/facilities/${f.slug}/doctors/${d.id}`} aria-label={`View profile of ${doctorName(d)}`}>
            View profile
          </Link>
        </div>
      }
    >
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
    </ResultCard>
  );
}

/** What happens after pressing the button, for the two ways of booking. */
export function NextSteps({ online }: { online: boolean }) {
  const steps = online ? ['Pick a free day and time.', 'Pay online if the hospital asks for it.', 'The hospital confirms. It is final when they do.'] : ['Say when you would like to come.', 'The facility calls you to agree a time.', 'Nothing is booked until they confirm.'];
  return (
    <ol className="next-steps">
      {steps.map((s) => (
        <li key={s}>{s}</li>
      ))}
    </ol>
  );
}

export function KeyFact({ icon, label, children }: { icon: IconName; label: string; children: ReactNode }) {
  return (
    <li>
      <Icon name={icon} />
      <span>
        <small>{label}</small>
        <strong>{children}</strong>
      </span>
    </li>
  );
}

/** At the top of a booking: which place this is, so nobody books at the wrong one. */
export function VisitTo({ f }: { f: Pick<Card, 'slug' | 'display_name' | 'facility_type' | 'city' | 'state' | 'verified'> & { address_line?: string | null } }) {
  return (
    <div className="panel visit-to">
      <Mark name={f.display_name} type={f.facility_type} />
      <div>
        <strong>
          <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link>
        </strong>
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
      <div>
        <h3>{s.name}</h3>
        <p className="meta">{categoryLabel(s.category)}{eta ? ` · ${eta}` : ''}</p>
        {s.description && <p>{s.description}</p>}
        {s.prep_instructions && (
          <p>
            <strong>Before you come: </strong>
            {s.prep_instructions}
          </p>
        )}
      </div>
      <div className="do">
        {s.price_from_minor !== null && <span className="price">from {formatNaira(s.price_from_minor)}</span>}
        {online ? (
          <>
            {!!s.online_price_minor && <span className="hint">{formatNaira(s.online_price_minor)} when you book online</span>}
            <Link className="btn secondary" href={`/facilities/${slug}/book-time?service=${s.id}`} aria-label={`Book a time for ${s.name}`}>
              Book a time
            </Link>
          </>
        ) : bookable && (
          <Link className="btn secondary" href={`/facilities/${slug}/book?service=${s.id}`}>
            Request this
          </Link>
        )}
      </div>
    </div>
  );
}
