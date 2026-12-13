import type { Metadata } from 'next';
import Link from 'next/link';
import { EmergencyNotice } from '@/components/chrome';
import { StateSelect } from '@/components/filters';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { getMeta, searchMedicines } from '@/lib/api';
import { AVAILABILITY, howLongAgo, prettyPhone, telHref } from '@/lib/format';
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

  return (
    <div className="wrap">
      <h1>Find a medicine</h1>
      <EmergencyNotice />
      <form action="/medicines" method="get" className="panel" aria-label="Search for a medicine">
        <div className="filters">
          <div className="field">
            <label htmlFor="q">Medicine name</label>
            <input id="q" type="search" name="q" required minLength={2} maxLength={80} defaultValue={q ?? ''} placeholder="For example: paracetamol" />
          </div>
          {meta && <StateSelect states={meta.states} value={values.state} />}
          <div className="checks">
            <label className="check">
              <input type="checkbox" name="in_stock" value="1" defaultChecked={values.in_stock} /> Only pharmacies reporting stock
            </label>
          </div>
        </div>
        <div className="actions">
          <button className="btn" type="submit">
            Search
          </button>
        </div>
      </form>

      <p className="notice" role="note">
        Availability is what each pharmacy last reported. It may be out of date and shows no quantities or prices. <strong>Call the pharmacy to confirm before you travel.</strong> Medicines marked “prescription” need a valid prescription.
      </p>

      {q && !searched && <p className="problem">Type at least 2 letters.</p>}
      {error ? <Problem error={error} /> : null}
      {result && result.data.length === 0 && (
        <div className="panel">
          <h2 style={{ marginTop: 0 }}>No pharmacy has reported this medicine</h2>
          <p>Not every pharmacy is listed here. Try another spelling or the generic name, or call a pharmacy near you.</p>
        </div>
      )}
      {result && result.data.length > 0 && (
        <>
          <p className="meta" aria-live="polite">
            {result.meta.total} result{result.meta.total === 1 ? '' : 's'}
          </p>
          <ul className="cards">
            {result.data.map((m) => {
              const a = AVAILABILITY[m.availability] ?? { label: m.availability, tone: 'warn' as const };
              return (
                <li key={`${m.facility.slug}-${m.medicine}`} className="card">
                  <h2>{m.medicine}</h2>
                  <ul className="badges" style={{ listStyle: 'none', padding: 0 }}>
                    <li className={`badge ${a.tone}`}>{a.label}</li>
                    {m.requires_prescription && <li className="badge">Prescription needed</li>}
                  </ul>
                  <p className="meta">Reported {howLongAgo(m.as_of)}</p>
                  <p>
                    <Link href={`/facilities/${m.facility.slug}`}>{m.facility.display_name}</Link>, {m.facility.city}, {m.facility.state}
                  </p>
                  {m.facility.phone && (
                    <div className="actions">
                      <a className="btn" href={telHref(m.facility.phone)}>
                        Call {prettyPhone(m.facility.phone)}
                      </a>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
          <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/medicines', values, { page: p === 1 ? undefined : String(p) })} />
        </>
      )}
    </div>
  );
}
