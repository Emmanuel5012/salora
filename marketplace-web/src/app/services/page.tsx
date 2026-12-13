import type { Metadata } from 'next';
import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { StateSelect } from '@/components/filters';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { getMeta, searchServices } from '@/lib/api';
import { categoryLabel, formatNaira, turnaround } from '@/lib/format';
import { inList, one, pageNumber, withParams } from '@/lib/query';
import { visitorIp } from '@/lib/server';
import type { Meta, Paged, ServiceHit } from '@/lib/types';

export const metadata: Metadata = { title: 'Tests and services', description: 'Find a laboratory test, scan or other service and the facilities that offer it.' };

export default async function ServicesPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  let meta: Meta | null = null;
  try {
    meta = await getMeta();
  } catch {
    meta = null;
  }
  const values = {
    q: one(raw, 'q'),
    category: meta ? inList(one(raw, 'category'), meta.service_categories) : undefined,
    state: meta ? inList(one(raw, 'state'), meta.states) : undefined,
  };
  const page = pageNumber(raw);
  const searched = !!values.q || !!values.category;

  let result: Paged<ServiceHit> | null = null;
  let error: unknown = null;
  if (searched) {
    try {
      result = await searchServices({ ...values, page }, await visitorIp());
    } catch (e) {
      error = e;
    }
  }

  return (
    <div className="wrap">
      <h1>Tests and services</h1>
      <EmergencyNotice />
      <form action="/services" method="get" className="panel" aria-label="Search for a test or service">
        <div className="filters">
          <div className="field">
            <label htmlFor="q">Test or service</label>
            <input id="q" type="search" name="q" minLength={2} maxLength={80} defaultValue={values.q ?? ''} placeholder="For example: blood count, X-ray" />
          </div>
          {meta && (
            <div className="field">
              <label htmlFor="category">Kind</label>
              <select id="category" name="category" defaultValue={values.category ?? ''}>
                <option value="">Any</option>
                {meta.service_categories.map((c) => (
                  <option key={c} value={c}>
                    {categoryLabel(c)}
                  </option>
                ))}
              </select>
            </div>
          )}
          {meta && <StateSelect states={meta.states} value={values.state} />}
        </div>
        <div className="actions">
          <button className="btn" type="submit">
            Search
          </button>
        </div>
      </form>

      {!searched && <p className="meta" style={{ marginTop: '1rem' }}>Type a test or service, or choose a kind, to see who offers it.</p>}
      {error ? <Problem error={error} /> : null}
      {result && result.data.length === 0 && (
        <div className="panel" style={{ marginTop: '1rem' }}>
          <h2 style={{ marginTop: 0 }}>Nothing found</h2>
          <p>No listed facility offers that. Try a shorter name or another kind of service.</p>
        </div>
      )}
      {result && result.data.length > 0 && (
        <>
          <p className="meta" aria-live="polite" style={{ marginTop: '1rem' }}>
            {result.meta.total} result{result.meta.total === 1 ? '' : 's'}
          </p>
          <ul className="cards">
            {result.data.map((h) => {
              const eta = turnaround(h.service.turnaround_hours);
              return (
                <li key={`${h.facility.slug}-${h.service.id}`} className="card">
                  <h2>{h.service.name}</h2>
                  <p className="meta">
                    {categoryLabel(h.service.category)}
                    {h.service.price_from_minor !== null ? ` · from ${formatNaira(h.service.price_from_minor)}` : ''}
                    {eta ? ` · ${eta}` : ''}
                  </p>
                  {h.service.description && <p>{h.service.description}</p>}
                  {h.service.prep_instructions && (
                    <p>
                      <strong>Before you come: </strong>
                      {h.service.prep_instructions}
                    </p>
                  )}
                  <p>
                    At <Link href={`/facilities/${h.facility.slug}`}>{h.facility.display_name}</Link>, {h.facility.city}, {h.facility.state}
                  </p>
                  <div className="actions">
                    {h.facility.accepts_booking_requests && (
                      <Link className="btn" href={`/facilities/${h.facility.slug}/book?service=${h.service.id}`}>
                        Request this
                      </Link>
                    )}
                    <Link className="btn secondary" href={`/facilities/${h.facility.slug}`}>
                      View facility
                    </Link>
                  </div>
                </li>
              );
            })}
          </ul>
          <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/services', values, { page: p === 1 ? undefined : String(p) })} />
        </>
      )}
    </div>
  );
}
