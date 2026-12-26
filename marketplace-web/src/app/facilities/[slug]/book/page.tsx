import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { EmergencyNotice } from '@/components/chrome';
import { BookingForm } from '@/components/booking-form';
import { NextSteps, VisitTo } from '@/components/facility';
import { Problem } from '@/components/problem';
import { getFacility } from '@/lib/api';
import { formatNaira } from '@/lib/format';
import type { FacilityDetail } from '@/lib/types';

type Props = { params: Promise<{ slug: string }>; searchParams: Promise<Record<string, string | string[] | undefined>> };

export const metadata: Metadata = { title: 'Request a booking', robots: { index: false, follow: false } };

export default async function BookPage({ params, searchParams }: Props) {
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

  if (!f.accepts_booking_requests) {
    return (
      <div className="narrow">
        <h1>Request a booking</h1>
        <p className="notice">{f.display_name} is not taking online requests. Please call them{f.phone ? ` on ${f.phone}` : ''}.</p>
        <Link href={`/facilities/${f.slug}`}>Back to {f.display_name}</Link>
      </div>
    );
  }

  const wanted = typeof raw.service === 'string' && f.services.some((s) => s.id === raw.service) ? raw.service : undefined;
  const doctor = typeof raw.provider === 'string' && f.providers.some((d) => d.id === raw.provider) ? raw.provider : undefined;
  return (
    <div className="wrap">
      <nav className="breadcrumbs" aria-label="Breadcrumb">
        <Link href="/facilities">Hospitals and clinics</Link> / <Link href={`/facilities/${f.slug}`}>{f.display_name}</Link> / Request
      </nav>
      <h1>Request a booking at {f.display_name}</h1>
      <p>Tell the facility when you would like to come. They will call you to confirm a time. Nothing is booked until they do.</p>
      <EmergencyNotice />
      <div className="cols">
        <div className="panel">
          <BookingForm
            slug={f.slug}
            serviceId={wanted}
            providerId={doctor}
            services={f.services.map((s) => ({ id: s.id, label: `${s.name}${s.price_from_minor !== null ? ` (from ${formatNaira(s.price_from_minor)})` : ''}` }))}
            providers={f.providers.map((d) => ({ id: d.id, label: `${d.title ? `${d.title} ` : ''}${d.full_name}${d.specialty ? `, ${d.specialty}` : ''}` }))}
          />
        </div>
        <aside>
          <VisitTo f={f} />
          <div className="panel">
            <h2>What happens next</h2>
            <NextSteps online={false} />
          </div>
        </aside>
      </div>
    </div>
  );
}
