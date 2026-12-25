import type { Metadata } from 'next';
import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { Applied, Choice, FilterButton, FilterPanel, StateSelect } from '@/components/filters';
import { ServiceCard } from '@/components/hits';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { Empty, Info, PageHead } from '@/components/states';
import { getMeta, searchServices } from '@/lib/api';
import { categoryLabel, formatNaira } from '@/lib/format';
import { inList, one, pageNumber, withParams } from '@/lib/query';
import { visitorIp } from '@/lib/server';
import type { Meta, Paged, ServiceHit } from '@/lib/types';

export const metadata: Metadata = { title: 'Tests and diagnostics', description: 'Find a laboratory test, scan or other service, what it costs from, and the facilities that offer it.' };

const PRICES = ['5000', '10000', '25000', '50000', '100000', '250000'];                       // naira

export default async function ServicesPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  let meta: Meta | null = null;
  try {
    meta = await getMeta();
  } catch {
    meta = null;
  }
  const typed = one(raw, 'q');
  const short = !!typed && typed.length < 2;
  const values = {
    q: short ? undefined : typed,
    category: meta ? inList(one(raw, 'category'), meta.service_categories) : undefined,
    state: meta ? inList(one(raw, 'state'), meta.states) : undefined,
    max_price: inList(one(raw, 'max_price'), PRICES),
    sort: inList(one(raw, 'sort'), ['price']),
  };
  const page = pageNumber(raw);
  const searched = !!values.q || !!values.category;

  let result: Paged<ServiceHit> | null = null;
  let error: unknown = null;
  if (searched) {
    try {
      const { max_price, ...rest } = values;
      result = await searchServices({ ...rest, max_price_minor: max_price ? Number(max_price) * 100 : undefined, page }, await visitorIp());
    } catch (e) {
      error = e;
    }
  }
  const upTo = (naira: string) => `Up to ${formatNaira(Number(naira) * 100)}`;
  const words = { q: values.q && `“${values.q}”`, state: values.state, max_price: values.max_price && upTo(values.max_price) };

  return (
    <div className="wrap">
      <PageHead title="Tests and diagnostics">Laboratory tests, scans and other services, with starting prices and how to prepare.</PageHead>
      <EmergencyNotice />
      {meta && (
        <nav aria-label="Kinds of service">
          <ul className="chips chip-row">
            {meta.service_categories.map((c) => (
              <li key={c}>
                <Link className="chip" href={withParams('/services', values, { category: c })} prefetch={false} aria-current={values.category === c ? 'page' : undefined}>
                  {categoryLabel(c)}
                </Link>
              </li>
            ))}
          </ul>
        </nav>
      )}
      <div className="listing">
        <FilterPanel action="/services" label="Search for a test or service">
          <div className="field">
            <label htmlFor="q">Test or service</label>
            <input id="q" type="search" name="q" minLength={2} maxLength={80} defaultValue={typed ?? ''} placeholder="Blood count, X-ray" />
          </div>
          {meta && <Choice id="category" label="Kind" value={values.category} options={meta.service_categories.map((c) => [c, categoryLabel(c)])} />}
          {meta && <StateSelect states={meta.states} value={values.state} />}
          <Choice id="max_price" label="Starting price" value={values.max_price} any="Any price" options={PRICES.map((p) => [p, upTo(p)])} />
          <Choice id="sort" label="Order" value={values.sort} any="By name" options={[['price', 'Lowest starting price first']]} />
        </FilterPanel>
        <div className="results">
          <div className="results-head">
            <p role="status">{result ? `${result.meta.total} result${result.meta.total === 1 ? '' : 's'}` : ''}</p>
            <FilterButton count={[values.category, values.state, values.max_price].filter(Boolean).length} />
          </div>
          <Applied base="/services" values={values} words={words} />
          {short && <p className="problem">Type at least 2 letters.</p>}
          {error ? <Problem error={error} /> : null}
          {!searched && !short && (
            <Empty icon="flask" title="Which test or service do you need?">
              Type its name in the search box, or choose a kind above, to see who offers it.
            </Empty>
          )}
          {result?.data.length === 0 && (
            <Empty icon="flask" title="Nothing found">
              No listed facility offers that. Try a shorter name, another kind of service, or a higher price.
            </Empty>
          )}
          {result && result.data.length > 0 && (
            <>
              <ul className="cards">
                {result.data.map((h) => (
                  <ServiceCard key={`${h.facility.slug}-${h.service.id}`} h={h} />
                ))}
              </ul>
              <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/services', values, { page: p === 1 ? undefined : String(p) })} />
              <Info>Prices are starting prices given by each facility, which confirms the actual price.{values.max_price ? ' Services without a listed price are left out while a price is chosen.' : ''}</Info>
            </>
          )}
        </div>
      </div>
    </div>
  );
}
