import type { Metadata } from 'next';
import { EmergencyNotice } from '@/components/chrome';
import { FacilityCard } from '@/components/facility';
import { FacilityFilters } from '@/components/filters';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { getMeta, searchFacilities } from '@/lib/api';
import { flag, inList, one, pageNumber, withParams } from '@/lib/query';
import { visitorIp } from '@/lib/server';
import type { FacilityCard as Card, Meta, Paged } from '@/lib/types';

export const metadata: Metadata = { title: 'Hospitals and clinics', description: 'Search hospitals, clinics, pharmacies and laboratories across Nigeria.' };

type Params = Promise<Record<string, string | string[] | undefined>>;

export default async function FacilitiesPage({ searchParams }: { searchParams: Params }) {
  const raw = await searchParams;
  let meta: Meta;
  try {
    meta = await getMeta();
  } catch (e) {
    return <Failure error={e} />;
  }
  const values = {
    q: one(raw, 'q'),
    state: inList(one(raw, 'state'), meta.states),
    city: one(raw, 'city'),
    type: inList(one(raw, 'type'), meta.facility_types),
    service_category: inList(one(raw, 'service_category'), meta.service_categories),
    insurer: one(raw, 'insurer'),
    emergency: flag(raw, 'emergency'),
    verified: flag(raw, 'verified'),
  };
  const page = pageNumber(raw);

  let result: Paged<Card> | null = null;
  let error: unknown = null;
  try {
    result = await searchFacilities({ ...values, page }, await visitorIp());
  } catch (e) {
    error = e;
  }

  return (
    <div className="wrap">
      <h1>Hospitals and clinics</h1>
      <EmergencyNotice />
      <FacilityFilters meta={meta} values={values} />
      {error ? (
        <Problem error={error} />
      ) : result && result.data.length === 0 ? (
        <div className="panel" style={{ marginTop: '1rem' }}>
          <h2 style={{ marginTop: 0 }}>Nothing found</h2>
          <p>No listed facility matches. Try fewer filters, a nearby city, or a different spelling.</p>
        </div>
      ) : result ? (
        <>
          <p aria-live="polite" className="meta" style={{ marginTop: '1rem' }}>
            {result.meta.total} {result.meta.total === 1 ? 'facility' : 'facilities'} found
          </p>
          <ul className="cards">
            {result.data.map((f) => (
              <FacilityCard key={f.slug} f={f} />
            ))}
          </ul>
          <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/facilities', values, { page: p === 1 ? undefined : String(p) })} />
        </>
      ) : null}
    </div>
  );
}

function Failure({ error }: { error: unknown }) {
  return (
    <div className="wrap">
      <h1>Hospitals and clinics</h1>
      <Problem error={error} />
    </div>
  );
}
