import type { ReactNode } from 'react';
import type { Records } from '@/lib/patient-types';
import { asPatient, type Caller } from '@/lib/session';
import { AccountPage, Nothing } from './account';
import { Problem } from './problem';
import { ApiError } from '@/lib/api';

/** One of the four lists of a patient's records: loads it as the signed-in person and shows it, or says why there is nothing. */
export async function RecordsPage<T>({ title, here, what, load, intro, item }: { title: string; here: string; what: string; load: (who: Caller) => Promise<Records<T>>; intro?: ReactNode; item: (row: T, n: number) => ReactNode }) {
  let list: Records<T>;
  try {
    list = await asPatient(here, load);
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;                 // a redirect to sign in must pass through
    return (
      <AccountPage title={title} here={here}>
        <Problem error={e} />
      </AccountPage>
    );
  }
  return (
    <AccountPage title={title} here={here}>
      {intro}
      {list.data.length === 0 ? <Nothing meta={list.meta} what={what} /> : <ul className="cards">{list.data.map(item)}</ul>}
      {list.data.length >= list.meta.limit && <p className="meta">Showing the newest {list.meta.limit}. Ask the hospital for anything older.</p>}
    </AccountPage>
  );
}
