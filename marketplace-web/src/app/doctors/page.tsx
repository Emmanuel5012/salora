import type { Metadata } from 'next';
import Link from 'next/link';
import { DoctorCard } from '@/components/facility';
import { Applied, Check, Choice, FilterButton, FilterPanel, StateSelect } from '@/components/filters';
import { Pagination } from '@/components/pagination';
import { Problem } from '@/components/problem';
import { Empty, Info, PageHead } from '@/components/states';
import { getMeta, searchDoctors } from '@/lib/api';
import { flag, inList, one, pageNumber, withParams } from '@/lib/query';
import { visitorIp } from '@/lib/server';
import type { DoctorPage, Meta } from '@/lib/types';

export const metadata: Metadata = { title: 'Find a doctor', description: 'Search doctors in Nigeria by name or specialty and see the hospital or clinic where they work.' };

export default async function DoctorsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  let meta: Meta | null = null;
  try {
    meta = await getMeta();
  } catch {
    meta = null;
  }
  const typed = one(raw, 'q')?.slice(0, 80);
  const short = !!typed && typed.length < 2;
  const values = { q: short ? undefined : typed, specialty: one(raw, 'specialty')?.slice(0, 100), state: meta ? inList(one(raw, 'state'), meta.states) : undefined, verified: flag(raw, 'verified') };
  let result: DoctorPage | null = null;
  let error: unknown = null;
  try {
    result = await searchDoctors({ ...values, page: pageNumber(raw) }, await visitorIp());
  } catch (e) {
    error = e;
  }
  const specialties = result?.meta.specialties ?? [];
  const words = { q: values.q && `“${values.q}”`, specialty: values.specialty, state: values.state, verified: 'At a verified listing' };

  return (
    <div className="wrap">
      <PageHead title="Find a doctor">Search by name or specialty, and see where each doctor works.</PageHead>
      <div className="listing">
        <FilterPanel action="/doctors" label="Search doctors">
          <div className="field">
            <label htmlFor="q">Name or specialty</label>
            <input id="q" type="search" name="q" minLength={2} maxLength={80} defaultValue={typed ?? ''} placeholder="Paediatrics" />
          </div>
          <Choice id="specialty" label="Specialty" value={values.specialty} options={[...new Set([...(values.specialty ? [values.specialty] : []), ...specialties])].map((s) => [s, s])} />
          {meta && <StateSelect states={meta.states} value={values.state} />}
          <Check name="verified" checked={values.verified}>
            Only at verified listings
          </Check>
        </FilterPanel>
        <div className="results">
          <div className="results-head">
            <p role="status">{result ? `${result.meta.total} doctor${result.meta.total === 1 ? '' : 's'} found` : ''}</p>
            <FilterButton count={Object.entries(words).filter(([k, w]) => w && values[k as keyof typeof values]).length} />
          </div>
          <Applied base="/doctors" values={values} words={words} />
          {short && <p className="problem">Type at least 2 letters.</p>}
          {error ? <Problem error={error} /> : null}
          {result?.data.length === 0 && (
            <Empty
              icon="doctor"
              title="No doctor found"
              actions={
                <Link className="btn" href="/facilities">
                  Search hospitals instead
                </Link>
              }
            >
              Doctors appear here only if they agreed to be listed. A hospital may have more doctors than you see here.
            </Empty>
          )}
          {result && result.data.length > 0 && (
            <>
              <ul className="cards">
                {result.data.map((d) => (
                  <DoctorCard key={d.doctor.id} {...d} />
                ))}
              </ul>
              <Pagination page={result.meta.page} total={result.meta.total} perPage={result.meta.per_page} pageHref={(p) => withParams('/doctors', values, { page: p === 1 ? undefined : String(p) })} />
              <Info>Each doctor is listed by their hospital, with their agreement. The hospital gives these details; ask it if you want to check a doctor’s registration.</Info>
            </>
          )}
        </div>
      </div>
    </div>
  );
}
