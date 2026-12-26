import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { At, BookLink, doctorName, KeyFact, NextSteps } from '@/components/facility';
import { Icon, PersonMark } from '@/components/icon';
import { Problem } from '@/components/problem';
import { Info } from '@/components/states';
import { getFacility } from '@/lib/api';
import { prettyPhone, telHref } from '@/lib/format';
import type { FacilityDetail, ProviderItem } from '@/lib/types';

export const revalidate = 120;

type Props = { params: Promise<{ slug: string; id: string }> };

async function load({ params }: Props): Promise<{ f: FacilityDetail; d: ProviderItem } | null> {
  const { slug, id } = await params;
  const f = await getFacility(slug);
  const d = f?.providers.find((p) => p.id === id);
  return f && d ? { f, d } : null;
}

export async function generateMetadata(props: Props): Promise<Metadata> {
  const found = await load(props).catch(() => null);
  if (!found) return { title: 'Doctor' };
  return { title: `${doctorName(found.d)}${found.d.specialty ? `, ${found.d.specialty}` : ''}`, description: `${doctorName(found.d)} at ${found.f.display_name}, ${found.f.city}.` };
}

export default async function DoctorPage(props: Props) {
  let found;
  try {
    found = await load(props);
  } catch (error) {
    return (
      <div className="wrap">
        <Problem error={error} />
      </div>
    );
  }
  if (!found) notFound();
  const { f, d } = found;
  return (
    <div className="wrap">
      <nav className="breadcrumbs" aria-label="Breadcrumb">
        <Link href="/doctors">Doctors</Link> / <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link> / {doctorName(d)}
      </nav>
      <div className="profile-head">
        <div className="cover" aria-hidden="true">
          <Icon name="doctor" />
        </div>
        <div className="body">
          <PersonMark name={d.full_name} big />
          <div>
            <h1>{doctorName(d)}</h1>
            <p className="with-icon meta">
              <Icon name="hospital" />
              <At f={f} />
            </p>
          </div>
          {(d.specialty || d.years_experience || d.languages?.length || d.licence_body) && (
            <ul className="key-facts" aria-label="At a glance">
              {d.specialty && (
                <KeyFact icon="doctor" label="Specialty">
                  {d.specialty}
                </KeyFact>
              )}
              {!!d.years_experience && (
                <KeyFact icon="clipboard" label="Experience">
                  {d.years_experience} years
                </KeyFact>
              )}
              {!!d.languages?.length && (
                <KeyFact icon="globe" label="Speaks">
                  {d.languages.join(', ')}
                </KeyFact>
              )}
              {d.licence_body && (
                <KeyFact icon="file" label="Registration body, stated by the facility">
                  {d.licence_body}
                </KeyFact>
              )}
            </ul>
          )}
        </div>
      </div>
      <div className="profile">
        <div>
          {d.bio && (
            <section aria-labelledby="about">
              <h2 id="about">About</h2>
              <p>{d.bio}</p>
            </section>
          )}
          <Info>Listed by {f.display_name}, with the doctor’s agreement. The facility gives these details; Salora does not check a doctor’s registration.</Info>
        </div>
        <aside>
          <div className="panel book-box">
            <h2>See {doctorName(d)}</h2>
            <p>
              {f.online_booking
                ? 'Pick a free time at the hospital. Each time shows the doctor it is with.'
                : f.accepts_booking_requests
                  ? 'Ask for a visit with this doctor. The facility calls you to agree a time.'
                  : 'This facility is not taking online requests. Please call them.'}
            </p>
            <div className="actions">
              {(f.online_booking || f.accepts_booking_requests) && <BookLink f={f} query={f.online_booking ? '' : `?provider=${d.id}`} />}
              {f.phone && (
                <a className="btn secondary" href={telHref(f.phone)}>
                  Call {prettyPhone(f.phone)}
                </a>
              )}
            </div>
            {(f.online_booking || f.accepts_booking_requests) && <NextSteps online={f.online_booking} />}
          </div>
        </aside>
      </div>
    </div>
  );
}
