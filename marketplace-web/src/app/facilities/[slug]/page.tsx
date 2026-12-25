import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { Badges, ServiceLine } from '@/components/facility';
import { EmergencyNotice } from '@/components/chrome';
import { Problem } from '@/components/problem';
import { getFacility } from '@/lib/api';
import { siteUrl } from '@/lib/config';
import { categoryLabel, openingHours, prettyPhone, telHref, typeLabel } from '@/lib/format';
import type { FacilityDetail, ServiceItem } from '@/lib/types';

export const revalidate = 120;

type Props = { params: Promise<{ slug: string }> };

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
  const byCategory = new Map<string, ServiceItem[]>();
  for (const s of f.services) byCategory.set(s.category, [...(byCategory.get(s.category) ?? []), s]);
  const mapHref = f.latitude !== null && f.longitude !== null ? `https://www.openstreetmap.org/?mlat=${f.latitude}&mlon=${f.longitude}#map=17/${f.latitude}/${f.longitude}` : null;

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
      <h1>{f.display_name}</h1>
      <p className="meta">
        {f.address_line ? `${f.address_line}, ` : ''}
        {f.city}, {f.state}
      </p>
      <Badges f={f} />
      <EmergencyNotice />

      <div className="cols">
        <div>
          {(f.description || f.summary) && (
            <section aria-labelledby="about">
              <h2 id="about" style={{ marginTop: 0 }}>About</h2>
              {(f.description ?? f.summary ?? '').split(/\n{2,}/).map((p, i) => (
                <p key={i}>{p}</p>
              ))}
            </section>
          )}

          <section aria-labelledby="services">
            <h2 id="services">Services</h2>
            {f.services.length === 0 && <p>This facility has not listed its services yet. Please call them.</p>}
            {[...byCategory.entries()].map(([category, items]) => (
              <div key={category} className="panel" style={{ marginBottom: '1rem' }}>
                <h3 style={{ marginTop: 0 }}>{categoryLabel(category)}</h3>
                {items.map((s) => (
                  <ServiceLine key={s.id} s={s} slug={f.slug} bookable={f.accepts_booking_requests} online={f.online_booking} />
                ))}
              </div>
            ))}
            <p className="meta">Prices marked “from” are starting prices. The facility confirms the actual price.</p>
          </section>

          {f.providers.length > 0 && (
            <section aria-labelledby="doctors">
              <h2 id="doctors">Doctors</h2>
              <p className="meta">Listed by the facility, with their agreement.</p>
              <ul className="cards">
                {f.providers.map((d) => (
                  <li key={d.id} className="card">
                    <h3>
                      {d.title ? `${d.title} ` : ''}
                      {d.full_name}
                    </h3>
                    <p className="meta">
                      {[d.specialty, d.years_experience ? `${d.years_experience} years' experience` : null, d.licence_body ? `Registered with ${d.licence_body}` : null].filter(Boolean).join(' · ')}
                    </p>
                    {d.bio && <p>{d.bio}</p>}
                    {d.languages && d.languages.length > 0 && <p className="meta">Speaks {d.languages.join(', ')}</p>}
                  </li>
                ))}
              </ul>
            </section>
          )}
        </div>

        <aside>
          <div className="panel">
            <h2 style={{ marginTop: 0 }}>Contact</h2>
            <dl className="facts">
              {f.phone && (
                <div>
                  <dt>Phone</dt>
                  <dd>
                    <a href={telHref(f.phone)}>{prettyPhone(f.phone)}</a>
                  </dd>
                </div>
              )}
              {f.email && (
                <div>
                  <dt>Email</dt>
                  <dd>
                    <a href={`mailto:${f.email}`}>{f.email}</a>
                  </dd>
                </div>
              )}
              {f.website && /^https?:\/\//i.test(f.website) && (
                <div>
                  <dt>Website</dt>
                  <dd>
                    <a href={f.website} rel="noopener noreferrer nofollow">
                      {f.website.replace(/^https?:\/\//i, '')}
                    </a>
                  </dd>
                </div>
              )}
              <div>
                <dt>Address</dt>
                <dd>
                  {[f.address_line, f.lga, f.city, f.state].filter(Boolean).join(', ')}
                  {mapHref && (
                    <>
                      {' '}
                      <a href={mapHref} rel="noopener noreferrer">
                        Show on a map
                      </a>
                    </>
                  )}
                </dd>
              </div>
              {f.insurers_accepted.length > 0 && (
                <div>
                  <dt>Insurance accepted</dt>
                  <dd>{f.insurers_accepted.join(', ')}</dd>
                </div>
              )}
            </dl>
            {f.online_booking && (
              <div className="actions">
                <Link className="btn" href={`/facilities/${f.slug}/book-time`}>
                  Book a time
                </Link>
              </div>
            )}
            {f.accepts_booking_requests ? (
              <div className="actions">
                <Link className={f.online_booking ? 'btn secondary' : 'btn'} href={`/facilities/${f.slug}/book`}>
                  Request a booking
                </Link>
              </div>
            ) : f.online_booking ? null : (
              <p className="notice">This facility is not taking online requests. Please call them.</p>
            )}
          </div>

          {hours.length > 0 && (
            <div className="panel" style={{ marginTop: '1rem' }}>
              <h2 style={{ marginTop: 0 }}>Opening hours</h2>
              <table className="hours">
                <tbody>
                  {hours.map((h) => (
                    <tr key={h.day}>
                      <th scope="row">{h.day}</th>
                      <td>{h.hours}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <p className="meta">Hours can change. Call to confirm.</p>
            </div>
          )}
        </aside>
      </div>
    </div>
  );
}
