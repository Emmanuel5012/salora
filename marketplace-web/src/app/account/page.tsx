import Link from 'next/link';
import { AccountPage, NextVisit, VisitCard } from '@/components/account';
import { Problem } from '@/components/problem';
import { Empty } from '@/components/states';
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
      {upcoming.length === 0 ? (
        <Empty
          icon="calendar"
          title="You have nothing coming up"
          actions={
            <Link className="btn" href="/facilities?bookable=1">
              Find a hospital and book
            </Link>
          }
        />
      ) : (
        <>
          <NextVisit v={upcoming[0]!} />
          {upcoming.length > 1 && (
            <>
              <h2>Also coming up</h2>
              <ul className="cards">{upcoming.slice(1).map((v, n) => <VisitCard key={v.reference ?? n} v={v} />)}</ul>
            </>
          )}
          <Link className="btn secondary" href="/facilities?bookable=1">
            Book another visit
          </Link>
        </>
      )}
      {past.length > 0 && (
        <>
          <h2>Earlier</h2>
          <ul className="cards">{past.map((v, n) => <VisitCard key={v.reference ?? n} v={v} />)}</ul>
        </>
      )}
    </AccountPage>
  );
}
