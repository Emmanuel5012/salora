import type { Metadata } from 'next';
import Link from 'next/link';
import { Applied, Check, FilterButton, FilterPanel, StateSelect } from '@/components/filters';
import { MedicineCard } from '@/components/hits';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { Empty, PageHead } from '@/components/states';
import { getMeta, searchMedicines } from '@/lib/api';
import { flag, inList, one, pageNumber, withParams } from '@/lib/query';
import { visitorIp } from '@/lib/server';
import type { Meta, MedicineHit, Paged } from '@/lib/types';

export const metadata: Metadata = { title: 'Find a medicine', description: 'See which pharmacies report having a medicine, then call to confirm.' };

export default async function MedicinesPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  let meta: Meta | null = null;
  try {
    meta = await getMeta();
  } catch {
    meta = null;
  }
  const q = one(raw, 'q');
  const values = { q, state: meta ? inList(one(raw, 'state'), meta.states) : undefined, in_stock: flag(raw, 'in_stock') };
  const page = pageNumber(raw);
  const searched = !!q && q.length >= 2;

  let result: Paged<MedicineHit> | null = null;
  let error: unknown = null;
  if (searched) {
    try {
      result = await searchMedicines({ q: q!, state: values.state, in_stock: values.in_stock, page }, await visitorIp());
    } catch (e) {
      error = e;
    }
  }
  const pharmacies = (
    <Link className="btn secondary" href={withParams('/facilities', { type: 'pharmacy', state: values.state }, {})}>
      Browse pharmacies
    </Link>
  );

  return (
    <div className="wrap">
      <PageHead title="Medicines and pharmacies">Find which pharmacies report having a medicine.</PageHead>
      <p className="notice" role="note">
        Availability is what each pharmacy last reported. It may be out of date and shows no quantities or prices. <strong>Call the pharmacy to confirm before you travel.</strong> Medicines marked “prescription” need a valid prescription.
      </p>
      <div className="listing">
        <FilterPanel action="/medicines" label="Search for a medicine">
          <div className="field">
            <label htmlFor="q">Medicine name</label>
            <input id="q" type="search" name="q" required minLength={2} maxLength={80} defaultValue={q ?? ''} placeholder="Paracetamol" />
          </div>
          {meta && <StateSelect states={meta.states} value={values.state} />}
          <Check name="in_stock" checked={values.in_stock}>
            Only pharmacies reporting stock
          </Check>
        </FilterPanel>
        <div className="results">
          <div className="results-head">
            <p role="status">{result ? `${result.meta.total} result${result.meta.total === 1 ? '' : 's'}` : ''}</p>
            <FilterButton count={[values.state, values.in_stock].filter(Boolean).length} />
          </div>
          <Applied base="/medicines" values={values} words={{ state: values.state, in_stock: 'Reporting stock' }} />
          {q && !searched && <p className="problem">Type at least 2 letters.</p>}
          {error ? <Problem error={error} /> : null}
          {!q && (
            <Empty icon="pill" title="Which medicine do you need?" actions={pharmacies}>
              Type its name in the search box. The generic name, such as paracetamol, finds more.
            </Empty>
          )}
          {result?.data.length === 0 && (
            <Empty icon="pill" title="No pharmacy has reported this medicine" actions={pharmacies}>
              Not every pharmacy is listed here. Try another spelling or the generic name, or call a pharmacy near you.
            </Empty>
          )}
          {result && result.data.length > 0 && (
            <>
              <ul className="cards">
                {result.data.map((m) => (
                  <MedicineCard key={`${m.facility.slug}-${m.medicine}`} m={m} />
                ))}
              </ul>
              <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/medicines', values, { page: p === 1 ? undefined : String(p) })} />
            </>
          )}
        </div>
      </div>
    </div>
  );
}
