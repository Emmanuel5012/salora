import Link from 'next/link';
import { AccountPage, VisitCard } from '@/components/account';
import { Problem } from '@/components/problem';
import { ApiError } from '@/lib/api';
import { appointments } from '@/lib/patient-api';
import type { Visit } from '@/lib/patient-types';
import { asPatient } from '@/lib/session';

const OVER = ['declined', 'cancelled', 'expired', 'completed', 'no_show'];

export default async function AppointmentsPage() {
  let visits: Visit[];
  try {
    visits = (await asPatient('/account', appointments)).data;
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return (
      <AccountPage title="Appointments" here="/account">
        <Problem error={e} />
      </AccountPage>
    );
  }
  const now = Date.now();
  const isNext = (v: Visit) => !OVER.includes(v.status) && (!v.ends_at || new Date(v.ends_at).getTime() > now);
  const upcoming = visits.filter(isNext).reverse();            // soonest first; the API lists newest first
  const past = visits.filter((v) => !isNext(v));
  return (
    <AccountPage title="Appointments" here="/account">
      <h2>Coming up</h2>
      {upcoming.length === 0 ? <p>You have nothing coming up.</p> : <ul className="cards">{upcoming.map((v, n) => <VisitCard key={v.reference ?? n} v={v} />)}</ul>}
      <Link className="btn" href="/facilities">
        Find a hospital and book
      </Link>
      {past.length > 0 && (
        <>
          <h2>Earlier</h2>
          <ul className="cards">{past.map((v, n) => <VisitCard key={v.reference ?? n} v={v} />)}</ul>
        </>
      )}
    </AccountPage>
  );
}
