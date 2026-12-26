import type { Metadata } from 'next';
import Link from 'next/link';
import { redirect } from 'next/navigation';
import type { ReactNode } from 'react';
import { EmergencyNotice } from '@/components/chrome';
import { DoctorCard, FacilityCard } from '@/components/facility';
import { MedicineCard, ServiceCard } from '@/components/hits';
import { Icon } from '@/components/icon';
import { Problem } from '@/components/problem';
import { SearchBox } from '@/components/search-box';
import { Empty, PageHead } from '@/components/states';
import { getMeta, searchDoctors, searchFacilities, searchMedicines, searchServices } from '@/lib/api';
import { inList, one, withParams } from '@/lib/query';
import { kindHref } from '@/lib/search';
import { visitorIp } from '@/lib/server';
import type { Meta } from '@/lib/types';

export const metadata: Metadata = { title: 'Search', robots: { index: false, follow: true } };

/** A search of everything: the first few of each kind, each with a link to all of them. A search of one kind goes straight to its own page. */
export default async function SearchPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  let meta: Meta | null = null;
  try {
    meta = await getMeta();
  } catch {
    meta = null;
  }
  const q = one(raw, 'q')?.slice(0, 80);
  const state = meta ? inList(one(raw, 'state'), meta.states) : undefined;
  const own = kindHref(one(raw, 'kind'), q, state);
  if (own) redirect(own);
  if (!q) redirect(withParams('/facilities', { state }, {}));

  const box = <SearchBox states={meta?.states ?? []} q={q} state={state} plain />;
  if (q.length < 2)
    return (
      <div className="wrap">
        <PageHead title="Search" below={box} />
        <p className="problem">Type at least 2 letters.</p>
      </div>
    );

  const ip = await visitorIp();
  const ask = { q, state, per_page: 3 };
  const [places, doctors, services, medicines] = await Promise.allSettled([searchFacilities(ask, ip), searchDoctors(ask, ip), searchServices(ask, ip), searchMedicines(ask, ip)]);
  const all = [places, doctors, services, medicines];
  const failed = all.find((r) => r.status === 'rejected');
  const nothing = all.every((r) => r.status === 'fulfilled' && r.value.meta.total === 0);
  const href = (base: string) => withParams(base, { q, state }, {});

  return (
    <div className="wrap">
      <PageHead title={`Results for “${q}”${state ? ` in ${state}` : ''}`} below={box} />
      <div className="results">
        {failed && <Problem error={failed.reason} />}
        {nothing && (
          <Empty
            title="Nothing found"
            actions={
              <>
                {state && (
                  <Link className="btn" href={withParams('/search', { q }, {})}>
                    Search all of Nigeria
                  </Link>
                )}
                <Link className="btn secondary" href="/facilities">
                  Browse hospitals and clinics
                </Link>
              </>
            }
          >
            Try a shorter word or another spelling. Only places that joined Salora are listed here.
          </Empty>
        )}
        {places.status === 'fulfilled' && (
          <Group title="Hospitals, clinics and pharmacies" total={places.value.meta.total} href={href('/facilities')}>
            {places.value.data.map((f) => (
              <FacilityCard key={f.slug} f={f} as="h3" />
            ))}
          </Group>
        )}
        {doctors.status === 'fulfilled' && (
          <Group title="Doctors" total={doctors.value.meta.total} href={href('/doctors')}>
            {doctors.value.data.map((d) => (
              <DoctorCard key={d.doctor.id} {...d} as="h3" />
            ))}
          </Group>
        )}
        {services.status === 'fulfilled' && (
          <Group title="Tests and services" total={services.value.meta.total} href={href('/services')}>
            {services.value.data.map((h) => (
              <ServiceCard key={h.service.id} h={h} as="h3" />
            ))}
          </Group>
        )}
        {medicines.status === 'fulfilled' && (
          <Group title="Medicines" total={medicines.value.meta.total} href={href('/medicines')}>
            {medicines.value.data.map((m) => (
              <MedicineCard key={`${m.facility.slug}-${m.medicine}`} m={m} as="h3" />
            ))}
          </Group>
        )}
      </div>
      <div style={{ marginTop: '2rem' }}>
        <EmergencyNotice />
      </div>
    </div>
  );
}

function Group({ title, total, href, children }: { title: string; total: number; href: string; children: ReactNode[] }) {
  if (total === 0) return null;
  return (
    <section aria-label={title}>
      <div className="section-head">
        <h2>
          {title} ({total})
        </h2>
        {total > children.length && (
          <Link className="link-button" href={href}>
            See all {total}
            <span className="sr-only"> {title.toLowerCase()}</span>
            <Icon name="right" />
          </Link>
        )}
      </div>
      <ul className="cards">{children}</ul>
    </section>
  );
}
