import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { Badges, BookLink, DoctorCard, KeyFact, NextSteps, ServiceLine } from '@/components/facility';
import { EmergencyNotice } from '@/components/chrome';
import { Icon, Mark, typeIcon, type IconName } from '@/components/icon';
import { Problem } from '@/components/problem';
import { SaveButton } from '@/components/save-button';
import { getFacility } from '@/lib/api';
import { siteUrl } from '@/lib/config';
import { categoryLabel, formatNaira, hoursToday, openingHours, prettyPhone, telHref, todayKey, typeLabel } from '@/lib/format';
import type { FacilityDetail, ServiceItem } from '@/lib/types';

export const revalidate = 120;

type Props = { params: Promise<{ slug: string }> };

const TESTS = ['laboratory', 'imaging', 'diagnostics'];

async function load(slug: string): Promise<{ f: FacilityDetail | null; error?: unknown }> {
  try {
    return { f: await getFacility(slug) };
  } catch (error) {
    return { f: null, error };
  }
}

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { slug } = await params;
  const { f } = await load(slug);
  if (!f) return { title: 'Facility' };
  return {
    title: `${f.display_name}, ${f.city}`,
    description: f.summary ?? `${typeLabel(f.facility_type)} in ${f.city}, ${f.state}.`,
    alternates: { canonical: `${siteUrl()}/facilities/${f.slug}` },
  };
}

export default async function FacilityPage({ params }: Props) {
  const { slug } = await params;
  const { f, error } = await load(slug);
  if (error) {
    return (
      <div className="wrap">
        <Problem error={error} />
      </div>
    );
  }
  if (!f) notFound();

  const hours = openingHours(f.opening_hours);
  const today = todayKey();
  const tests = f.services.filter((s) => TESTS.includes(s.category));
  const care = f.services.filter((s) => !TESTS.includes(s.category));
  const departments = f.departments ?? [];
  const address = [...new Set([f.address_line, f.lga, f.city, f.state].filter(Boolean))].join(', ');
  const placed = f.latitude !== null && f.longitude !== null;
  const mapHref = placed ? `https://www.openstreetmap.org/?mlat=${f.latitude}&mlon=${f.longitude}#map=17/${f.latitude}/${f.longitude}` : null;
  const wayHref = placed ? `https://www.openstreetmap.org/directions?to=${f.latitude}%2C${f.longitude}` : null;
  const about = f.description ?? f.summary;
  const consult = f.services.filter((s) => s.category === 'consultation' && s.price_from_minor !== null).map((s) => s.price_from_minor!);
  const website = f.website && /^https?:\/\//i.test(f.website) ? f.website : null;
  const bookable = f.online_booking || f.accepts_booking_requests;

  const open = hoursToday(f.opening_hours);
  const facts = [
    open && (
      <KeyFact key="open" icon="clock" label="Hours today">
        {open}
      </KeyFact>
    ),
    consult.length > 0 && (
      <KeyFact key="price" icon="wallet" label="Consultation">
        from {formatNaira(Math.min(...consult))}
      </KeyFact>
    ),
    f.providers.length > 0 && (
      <KeyFact key="doctors" icon="doctor" label="Doctors listed here">
        {f.providers.length}
      </KeyFact>
    ),
    f.insurers_accepted.length > 0 && (
      <KeyFact key="insurance" icon="shield" label="Insurance accepted">
        {f.insurers_accepted.length === 1 ? f.insurers_accepted[0] : `${f.insurers_accepted.length} insurers`}
      </KeyFact>
    ),
  ].filter(Boolean);

  const sections = [
    about && ['about', 'About'],
    ['services', 'Services'],
    tests.length > 0 && ['tests', 'Tests and scans'],
    departments.length > 0 && ['departments', 'Departments'],
    f.providers.length > 0 && ['doctors', 'Doctors'],
    hours.length > 0 && ['hours', 'Opening hours'],
    f.insurers_accepted.length > 0 && ['insurance', 'Insurance'],
    ['contact', 'Contact'],
  ].filter((s): s is [string, string] => Array.isArray(s));

  // Structured data helps search engines show the facility properly. It contains only what is already public on this page.
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': f.facility_type === 'pharmacy' ? 'Pharmacy' : f.facility_type === 'hospital' ? 'Hospital' : 'MedicalClinic',
    name: f.display_name,
    url: `${siteUrl()}/facilities/${f.slug}`,
    telephone: f.phone ?? undefined,
    address: { '@type': 'PostalAddress', streetAddress: f.address_line ?? undefined, addressLocality: f.city, addressRegion: f.state, addressCountry: 'NG' },
  };

  return (
    <div className="wrap">
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, '\\u003c') }} />
      <nav className="breadcrumbs" aria-label="Breadcrumb">
        <Link href="/facilities">Hospitals and clinics</Link> / {f.display_name}
      </nav>
      <div className="profile-head">
        <div className="cover" aria-hidden="true">
          <Icon name={typeIcon(f.facility_type)} />
        </div>
        <div className="body">
          <Mark name={f.display_name} type={f.facility_type} big />
          <div>
            <h1>{f.display_name}</h1>
            <p className="with-icon meta">
              <Icon name="pin" />
              {address}
            </p>
            <Badges f={f} />
            {f.summary && f.description && <p className="in-short">{f.summary}</p>}
          </div>
          <div className="actions">
            {f.phone && (
              <a className="btn secondary" href={telHref(f.phone)}>
                <Icon name="phone" />
                Call
              </a>
            )}
            {wayHref && (
              <a className="btn secondary" href={wayHref} rel="noopener noreferrer">
                <Icon name="directions" />
                Directions
              </a>
            )}
            {website && (
              <a className="btn secondary" href={website} rel="noopener noreferrer nofollow">
                <Icon name="globe" />
                Website
              </a>
            )}
            <SaveButton place={{ slug: f.slug, name: f.display_name, type: f.facility_type, city: f.city, state: f.state }} />
          </div>
          {facts.length > 0 && (
            <ul className="key-facts" aria-label="At a glance">
              {facts}
            </ul>
          )}
        </div>
      </div>

      <nav className="section-nav" aria-label="On this page">
        {sections.map(([id, label]) => (
          <a key={id} href={`#${id}`}>
            {label}
          </a>
        ))}
      </nav>

      <div className="profile">
        <div>
          {about && (
            <section id="about" aria-labelledby="about-h">
              <h2 id="about-h">About</h2>
              {about.split(/\n{2,}/).map((p, i) => (
                <p key={i}>{p}</p>
              ))}
            </section>
          )}

          <section id="services" aria-labelledby="services-h">
            <h2 id="services-h">Services</h2>
            {f.services.length === 0 && <p>This facility has not listed its services yet. Please call them.</p>}
            {f.services.length > 0 && care.length === 0 && <p>This facility lists tests and scans only.</p>}
            <Catalogue items={care} f={f} />
          </section>

          {tests.length > 0 && (
            <section id="tests" aria-labelledby="tests-h">
              <h2 id="tests-h">Tests and scans</h2>
              <Catalogue items={tests} f={f} />
            </section>
          )}
          {f.services.length > 0 && <p className="meta">Prices marked “from” are starting prices. The facility confirms the actual price.</p>}

          {departments.length > 0 && (
            <section id="departments" aria-labelledby="departments-h">
              <h2 id="departments-h">Departments</h2>
              <ul className="amenities">
                {departments.map((d) => (
                  <li key={d.name}>
                    <Icon name="hospital" />
                    <span>
                      {d.name}
                      {d.hours && <span className="hint">{d.hours}</span>}
                      {d.phone && <a href={telHref(d.phone)}>{prettyPhone(d.phone)}</a>}
                    </span>
                  </li>
                ))}
              </ul>
            </section>
          )}

          {f.providers.length > 0 && (
            <section id="doctors" aria-labelledby="doctors-h">
              <h2 id="doctors-h">Doctors</h2>
              <p className="meta">Listed by the facility, with their agreement.</p>
              <ul className="cards grid">
                {f.providers.map((d) => (
                  <DoctorCard key={d.id} doctor={d} facility={f} as="h3" here />
                ))}
              </ul>
            </section>
          )}

          {hours.length > 0 && (
            <section id="hours" aria-labelledby="hours-h">
              <h2 id="hours-h">Opening hours</h2>
              <div className="panel">
                <table className="hours">
                  <tbody>
                    {hours.map((h) => (
                      <tr key={h.day} className={h.key === today ? 'today' : undefined}>
                        <th scope="row">
                          {h.day}
                          {h.key === today && ' (today)'}
                        </th>
                        <td>{h.hours}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                <p className="meta" style={{ margin: '0.8rem 0 0' }}>
                  Given by the facility. Hours can change, so call to confirm.
                </p>
              </div>
            </section>
          )}

          {f.insurers_accepted.length > 0 && (
            <section id="insurance" aria-labelledby="insurance-h">
              <h2 id="insurance-h">Insurance accepted</h2>
              <ul className="amenities">
                {f.insurers_accepted.map((n) => (
                  <li key={n}>
                    <Icon name="shield" />
                    {n}
                  </li>
                ))}
              </ul>
              <p className="meta" style={{ marginTop: '0.7rem' }}>
                Ask whether your own plan covers the visit.
              </p>
            </section>
          )}

          <section id="contact" aria-labelledby="contact-h">
            <h2 id="contact-h">Contact</h2>
            <dl className="facts panel">
              {f.phone && (
                <Fact icon="phone" label="Phone">
                  <a href={telHref(f.phone)}>{prettyPhone(f.phone)}</a>
                </Fact>
              )}
              {f.email && (
                <Fact icon="mail" label="Email">
                  <a href={`mailto:${f.email}`}>{f.email}</a>
                </Fact>
              )}
              {website && (
                <Fact icon="globe" label="Website">
                  <a href={website} rel="noopener noreferrer nofollow">
                    {website.replace(/^https?:\/\//i, '')}
                  </a>
                </Fact>
              )}
              <Fact icon="pin" label="Address">
                {address}{' '}
                {mapHref && (
                  <a href={mapHref} rel="noopener noreferrer">
                    Show on a map
                  </a>
                )}
              </Fact>
            </dl>
          </section>
        </div>

        <aside>
          <div className="panel book-box">
            <h2>{bookable ? 'Book a visit' : 'Get in touch'}</h2>
            {consult.length > 0 && (
              <p>
                Consultation from <span className="price">{formatNaira(Math.min(...consult))}</span>
              </p>
            )}
            {!bookable && <p className="notice">This facility is not taking online requests. Please call them.</p>}
            <div className="actions">
              {bookable && <BookLink f={f} />}
              {f.online_booking && f.accepts_booking_requests && (
                <Link className="btn secondary" href={`/facilities/${f.slug}/book`}>
                  Request a booking
                </Link>
              )}
              {f.phone && (
                <a className={bookable ? 'btn secondary' : 'btn'} href={telHref(f.phone)}>
                  <Icon name="phone" />
                  Call {prettyPhone(f.phone)}
                </a>
              )}
            </div>
            {bookable && <NextSteps online={f.online_booking} />}
          </div>
          <div style={{ marginTop: '1rem' }}>
            <EmergencyNotice />
          </div>
        </aside>
      </div>
      {(bookable || f.phone) && (
        <div className="mobile-bar">
          {bookable && <BookLink f={f} />}
          {f.phone && (
            <a className={bookable ? 'btn secondary' : 'btn'} href={telHref(f.phone)}>
              <Icon name="phone" />
              Call
            </a>
          )}
        </div>
      )}
    </div>
  );
}

function Catalogue({ items, f }: { items: ServiceItem[]; f: FacilityDetail }) {
  const byCategory = new Map<string, ServiceItem[]>();
  for (const s of items) byCategory.set(s.category, [...(byCategory.get(s.category) ?? []), s]);
  return [...byCategory.entries()].map(([category, list]) => (
    <div key={category} className="panel" role="group" aria-label={categoryLabel(category)} style={{ marginBottom: '1rem' }}>
      {list.map((s) => (
        <ServiceLine key={s.id} s={s} slug={f.slug} bookable={f.accepts_booking_requests} online={f.online_booking} />
      ))}
    </div>
  ));
}

function Fact({ icon, label, children }: { icon: IconName; label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="with-icon">
        <Icon name={icon} />
        {label}
      </dt>
      <dd>{children}</dd>
    </div>
  );
}
