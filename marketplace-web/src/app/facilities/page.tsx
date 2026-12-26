import type { Metadata } from 'next';
import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { FacilityCard } from '@/components/facility';
import { Applied, FacilityFilters, MainSearch } from '@/components/filters';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { Empty, PageHead } from '@/components/states';
import { getInsurers, getMeta, searchFacilities } from '@/lib/api';
import { categoryLabel } from '@/lib/format';
import { typeIcon } from '@/components/icon';
import type { PhotoName } from '@/lib/photos';
import { flag, inList, one, pageNumber, withParams } from '@/lib/query';
import { visitorIp } from '@/lib/server';
import type { FacilityCard as Card, Meta, Paged } from '@/lib/types';

type Params = Promise<Record<string, string | string[] | undefined>>;

const KINDS: Record<string, { title: string; tab: string; text: string }> = {
  '': { title: 'Hospitals and clinics', tab: 'All', text: 'Every place listed on Salora. Compare services, hours, insurance and starting prices.' },
  hospital: { title: 'Hospitals', tab: 'Hospitals', text: 'Hospitals listed on Salora, with their services and how to book.' },
  clinic: { title: 'Clinics', tab: 'Clinics', text: 'Clinics listed on Salora, with their services and how to book.' },
  pharmacy: { title: 'Pharmacies', tab: 'Pharmacies', text: 'Pharmacies listed on Salora. Looking for one medicine? Search for it by name.' },
  laboratory: { title: 'Laboratories', tab: 'Laboratories', text: 'Laboratories listed on Salora, the tests they offer and how to prepare.' },
  diagnostic: { title: 'Diagnostic centres', tab: 'Diagnostic centres', text: 'Centres for X-ray, ultrasound and other scans.' },
  dental: { title: 'Dental clinics', tab: 'Dental', text: 'Dental clinics listed on Salora.' },
};
const PICTURE: Record<string, PhotoName> = { pharmacy: 'pharmacy', laboratory: 'laboratory', diagnostic: 'scan' };
const kind = (type?: string) => KINDS[type ?? ''] ?? KINDS['']!;

export async function generateMetadata({ searchParams }: { searchParams: Params }): Promise<Metadata> {
  const k = kind(one(await searchParams, 'type'));
  return { title: k.title, description: `${k.text} Search across Nigeria.` };
}

export default async function FacilitiesPage({ searchParams }: { searchParams: Params }) {
  const raw = await searchParams;
  let meta: Meta;
  try {
    meta = await getMeta();
  } catch (error) {
    return (
      <div className="wrap">
        <PageHead title="Hospitals and clinics" />
        <Problem error={error} />
      </div>
    );
  }
  const values = {
    q: one(raw, 'q'),
    state: inList(one(raw, 'state'), meta.states),
    city: one(raw, 'city'),
    type: inList(one(raw, 'type'), meta.facility_types),
    service_category: inList(one(raw, 'service_category'), meta.service_categories),
    insurer: one(raw, 'insurer'),
    bookable: flag(raw, 'bookable'),
    emergency: flag(raw, 'emergency'),
    verified: flag(raw, 'verified'),
  };
  const insurers = await getInsurers();
  let result: Paged<Card> | null = null;
  let error: unknown = null;
  try {
    result = await searchFacilities({ ...values, page: pageNumber(raw) }, await visitorIp());
  } catch (e) {
    error = e;
  }
  const words = {
    q: values.q && `“${values.q}”`,
    state: values.state,
    city: values.city,
    service_category: values.service_category && categoryLabel(values.service_category),
    insurer: values.insurer,
    bookable: 'Can be booked here',
    emergency: 'Emergency services',
    verified: 'Verified',
  };
  const k = kind(values.type);
  const inUse = Object.entries(words).filter(([key, w]) => key !== 'q' && key !== 'state' && w && values[key as keyof typeof values]).length;

  return (
    <div className="wrap">
      <PageHead title={k.title} icon={typeIcon(values.type ?? 'hospital')} photo={PICTURE[values.type ?? ''] ?? 'reception'} below={<MainSearch label="Name, service or area" value={values.q} placeholder="Maternity, Ikeja" states={meta.states} state={values.state} count={inUse} />}>
        {k.text}
      </PageHead>
      <EmergencyNotice />
      <nav aria-label="Kinds of facility">
        <ul className="chips chip-row">
          {['', ...meta.facility_types.filter((t) => KINDS[t])].map((t) => (
            <li key={t}>
              <Link className="chip" href={withParams('/facilities', values, { type: t || undefined })} prefetch={false} aria-current={(values.type ?? '') === t ? 'page' : undefined}>
                {kind(t).tab}
              </Link>
            </li>
          ))}
        </ul>
      </nav>
      <div className="listing">
        <FacilityFilters meta={meta} values={values} insurers={insurers} />
        <div className="results">
          <div className="results-head">
            <p role="status">{result ? `${result.meta.total} ${result.meta.total === 1 ? 'facility' : 'facilities'} found` : ''}</p>
          </div>
          <Applied base="/facilities" values={values} words={words} />
          {error ? <Problem error={error} /> : null}
          {result?.data.length === 0 && (
            <Empty
              title="Nothing found"
              actions={
                <Link className="btn" href="/facilities">
                  Show every facility
                </Link>
              }
            >
              No listed facility matches. Try fewer filters, a nearby city, or a different spelling.
            </Empty>
          )}
          {result && result.data.length > 0 && (
            <>
              <ul className="cards">
                {result.data.map((f) => (
                  <FacilityCard key={f.slug} f={f} />
                ))}
              </ul>
              <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/facilities', values, { page: p === 1 ? undefined : String(p) })} />
            </>
          )}
        </div>
      </div>
    </div>
  );
}
