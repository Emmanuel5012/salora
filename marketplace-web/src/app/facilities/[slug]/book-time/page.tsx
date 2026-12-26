import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { EmergencyNotice } from '@/components/chrome';
import { DateTile } from '@/components/date-tile';
import { NextSteps, VisitTo } from '@/components/facility';
import { Problem } from '@/components/problem';
import { TimeForm } from '@/components/time-form';
import { byDay } from '@/lib/account';
import { ApiError, getFacility } from '@/lib/api';
import { formatDate, formatNaira } from '@/lib/format';
import { registerHref, signInHref } from '@/lib/next-path';
import { slots as loadSlots } from '@/lib/patient-api';
import type { Slot } from '@/lib/patient-types';
import { asPatient, getToken } from '@/lib/session';
import type { FacilityDetail } from '@/lib/types';

type Props = { params: Promise<{ slug: string }>; searchParams: Promise<Record<string, string | string[] | undefined>> };

export const metadata: Metadata = { title: 'Book a time', robots: { index: false, follow: false } };

export default async function BookTimePage({ params, searchParams }: Props) {
  const { slug } = await params;
  const raw = await searchParams;
  let f: FacilityDetail | null;
  try {
    f = await getFacility(slug);
  } catch (error) {
    return (
      <div className="narrow">
        <Problem error={error} />
      </div>
    );
  }
  if (!f) notFound();

  const service = typeof raw.service === 'string' && f.services.some((s) => s.id === raw.service) ? raw.service : undefined;
  const here = `/facilities/${f.slug}/book-time${service ? `?service=${service}` : ''}`;
  const top = (
    <>
      <nav className="breadcrumbs" aria-label="Breadcrumb">
        <Link href="/facilities">Hospitals and clinics</Link> / <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link> / Book a time
      </nav>
      <h1>Book a time at {f.display_name}</h1>
      <VisitTo f={f} />
      <EmergencyNotice />
    </>
  );
  const call = f.accepts_booking_requests ? (
    <p>
      You can also <Link href={`/facilities/${f.slug}/book`}>send a request</Link> and they will call you.
    </p>
  ) : (
    f.phone && <p>Please call them on {f.phone}.</p>
  );

  if (!f.online_booking || f.services.length === 0) {
    return (
      <div className="narrow">
        {top}
        <p className="notice">{f.display_name} does not offer set times online.</p>
        {call}
      </div>
    );
  }
  if (!(await getToken())) {
    return (
      <div className="narrow">
        {top}
        <div className="panel">
          <h2>Sign in to see the free times</h2>
          <p>You need a free account to see the free times and book one, so the hospital knows who is coming.</p>
          <div className="actions">
            <Link className="btn" href={registerHref(here)}>
              Create an account
            </Link>
            <Link className="btn secondary" href={signInHref(here)}>
              Sign in
            </Link>
          </div>
          <NextSteps online />
        </div>
        <div style={{ marginTop: '1rem' }}>{call}</div>
      </div>
    );
  }

  let open: Slot[];
  try {
    open = await asPatient(here, (who) => loadSlots(who, slug));
  } catch (error) {
    if (!(error instanceof ApiError)) throw error;
    return (
      <div className="narrow">
        {top}
        <Problem error={error} />
      </div>
    );
  }
  const days = byDay(open);
  const day = typeof raw.day === 'string' && days.has(raw.day) ? raw.day : [...days.keys()][0];
  if (!day) {
    return (
      <div className="narrow">
        {top}
        <p className="notice">There are no free times at the moment.</p>
        {call}
      </div>
    );
  }
  return (
    <div className="wrap">
      {top}
      <TimeForm
        key={day}
        slug={f.slug}
        hospital={f.display_name}
        dayLabel={formatDate(day)}
        slots={days.get(day)!}
        serviceId={service}
        payable={f.services.some((s) => s.online_price_minor)}
        services={f.services.map((s) => ({
          id: s.id,
          name: s.name,
          label: `${s.name} (${s.online_price_minor ? `${formatNaira(s.online_price_minor)}, pay online` : 'pay at the hospital'})`,
          pay: s.online_price_minor ? `${formatNaira(s.online_price_minor)}, on the next page` : 'At the hospital',
        }))}
        days={
          <>
            <h2 id="pick-day">Pick a day</h2>
            <ul className="days" aria-labelledby="pick-day">
              {[...days].map(([d, list]) => (
                <li key={d}>
                  <Link href={`/facilities/${f.slug}/book-time?${new URLSearchParams({ ...(service ? { service } : {}), day: d })}`} scroll={false} prefetch={false} aria-current={d === day ? 'date' : undefined}>
                    <span className="sr-only">{formatDate(d)}, </span>
                    <DateTile iso={d} />
                    <span className="left">{list.length} free</span>
                  </Link>
                </li>
              ))}
            </ul>
          </>
        }
      />
    </div>
  );
}
