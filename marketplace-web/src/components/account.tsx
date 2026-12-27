import Link from 'next/link';
import type { ReactNode } from 'react';
import { signOutAccount } from '@/app/account/actions';
import { formatTime, PAYMENT, visitStatus } from '@/lib/account';
import { formatDate, formatDateTime, formatNaira, telHref } from '@/lib/format';
import type { Bill, LabResult, Prescription, Records, Visit } from '@/lib/patient-types';
import { DateTile } from './date-tile';
import { Icon, type IconName } from './icon';

const TABS: { href: string; label: string; icon: IconName }[] = [
  { href: '/account', label: 'Appointments', icon: 'calendar' },
  { href: '/account/prescriptions', label: 'Prescriptions', icon: 'pill' },
  { href: '/account/bills', label: 'Bills', icon: 'wallet' },
  { href: '/account/lab-results', label: 'Lab results', icon: 'flask' },
  { href: '/account/connect', label: 'Connect a hospital', icon: 'link' },
  { href: '/saved', label: 'Saved places', icon: 'heart' },
  { href: '/account/settings', label: 'My details', icon: 'user' },
];

export function AccountPage({ title, here, children }: { title: string; here?: string; children: ReactNode }) {
  return (
    <div className="wrap account">
      <aside>
        <nav className="tabs" aria-label="My account">
          {TABS.map((t) => (
            <Link key={t.href} href={t.href} prefetch={false} aria-current={t.href === here ? 'page' : undefined}>
              <Icon name={t.icon} />
              {t.label}
            </Link>
          ))}
        </nav>
      </aside>
      <div>
        <h1>{title}</h1>
        {children}
        <form action={signOutAccount} style={{ marginTop: '2.5rem' }}>
          <button className="btn secondary" type="submit">
            Sign out
          </button>
        </form>
      </div>
    </div>
  );
}

/** Explains an empty list: nothing yet, or no hospital has connected this account. */
export function Nothing({ meta, what }: { meta: Records<unknown>['meta']; what: string }) {
  return meta.hospitals.length === 0 ? (
    <div className="notice">
      <p>
        <strong>No hospital is connected yet.</strong> To protect your records, a hospital shows them here only after its staff have checked who you are.
      </p>
      <Link className="btn" href="/account/connect">
        How to connect
      </Link>
    </div>
  ) : (
    <p className="panel">
      {meta.hospitals.map((h) => h.name).join(', ')} {meta.hospitals.length === 1 ? 'has' : 'have'} no {what} to show you yet.
    </p>
  );
}

export function VisitCard({ v }: { v: Visit }) {
  const s = visitStatus(v.status);
  const title = v.starts_at ? formatDateTime(v.starts_at) : 'Time not set';
  return (
    <li className="card">
      <div className="card-top">
        {v.starts_at ? <DateTile iso={v.starts_at} /> : <span className="mark" aria-hidden="true"><Icon name="calendar" /></span>}
        <div>
          <h3>{v.reference ? <Link href={`/account/bookings/${v.reference}`}>{title}</Link> : title}</h3>
          <p className="meta">{[v.hospital.name, v.service, v.doctor].filter(Boolean).join(' · ')}</p>
          <p className="badges">
            <span className={`badge ${s.tone}`}>{s.label}</span>
          </p>
        </div>
      </div>
    </li>
  );
}

/** The nearest visit, said large: when, where, what is still to do. */
export function NextVisit({ v }: { v: Visit }) {
  const s = visitStatus(v.status);
  const mustPay = v.status === 'unpaid' && v.payment?.status === 'unpaid';
  return (
    <section className="next-visit" aria-labelledby="next-visit">
      {v.starts_at && <DateTile iso={v.starts_at} />}
      <div>
        <span className={`badge ${s.tone}`}>{s.label}</span>
        <h2 id="next-visit">{v.starts_at ? formatDateTime(v.starts_at) : 'Time not set'}</h2>
        <p>{[v.hospital.name, v.service, v.doctor].filter(Boolean).join(' · ')}</p>
        {mustPay && v.payment?.pay_before && <p>Pay by {formatTime(v.payment.pay_before)} to keep this time.</p>}
        <div className="actions">
          {v.reference && (
            <Link className="btn" href={`/account/bookings/${v.reference}`}>
              {mustPay ? 'Pay now' : 'See this booking'}
            </Link>
          )}
          {v.hospital.phone && (
            <a className="btn secondary" href={telHref(v.hospital.phone)}>
              Call the hospital
            </a>
          )}
        </div>
      </div>
    </section>
  );
}

export function PaymentLine({ v }: { v: Visit }) {
  if (!v.payment) return null;
  return (
    <>
      {v.payment.amount_minor !== null && <strong>{formatNaira(v.payment.amount_minor)}. </strong>}
      {PAYMENT[v.payment.status]}
    </>
  );
}

export function PrescriptionCard({ p }: { p: Prescription }) {
  const s = p.status === 'expired' ? { label: 'Expired', tone: 'bad' } : p.status === 'cancelled' ? { label: 'Cancelled by the doctor: do not use', tone: 'bad' } : { label: p.status.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()), tone: 'good' };
  return (
    <li className="card">
      <h2>{formatDate(p.date)}</h2>
      <p className="meta">{[p.hospital, p.prescribed_by, p.number].filter(Boolean).join(' · ')}</p>
      <span className={`badge ${s.tone}`}>{s.label}</span>
      <ul>
        {p.items.map((i, n) => (
          <li key={n}>
            <strong>{i.medicine}</strong>
            {[i.dose, i.route, i.frequency, i.duration_days ? `for ${i.duration_days} days` : null].filter(Boolean).map((x) => `, ${x}`).join('')}
            {i.instructions && <span className="hint">{i.instructions}</span>}
            {i.stopped_at && (
              <div>
                <span className="badge bad">Stopped on {formatDate(i.stopped_at)}: do not take it any more</span>
              </div>
            )}
          </li>
        ))}
      </ul>
      {p.valid_until && <p className="meta">Can be dispensed until {formatDate(p.valid_until)}</p>}
    </li>
  );
}

export function BillCard({ b }: { b: Bill }) {
  const row = (label: string, minor: number, strong = false) => (
    <tr>
      <th scope="row">{label}</th>
      <td className="num">{strong ? <strong>{formatNaira(minor)}</strong> : formatNaira(minor)}</td>
    </tr>
  );
  return (
    <li className="card">
      <h2>{b.hospital}</h2>
      <p className="meta">
        {formatDate(b.date)} · {b.number}
      </p>
      <span className={`badge ${b.balance_minor > 0 ? 'warn' : 'good'}`}>{b.balance_minor > 0 ? `${formatNaira(b.balance_minor)} left to pay` : 'Nothing left to pay'}</span>
      <table className="lines">
        <tbody>
          {b.items.map((i, n) => (
            <tr key={n}>
              <td>
                {i.description}
                {i.quantity !== 1 && ` × ${i.quantity}`}
              </td>
              <td className="num">{formatNaira(i.total_minor)}</td>
            </tr>
          ))}
          {row('Total', b.total_minor, true)}
          {b.credited_minor > 0 && row('Taken off', -b.credited_minor)}
          {b.insurer_minor > 0 && row('Insurance', -b.insurer_minor)}
          {b.paid_minor > 0 && row('Paid', -b.paid_minor)}
        </tbody>
      </table>
      {b.payments.length > 0 && <p className="meta">Receipts: {b.payments.map((p) => `${p.receipt} (${formatNaira(p.amount_minor)})`).join(', ')}</p>}
    </li>
  );
}

export function LabCard({ r }: { r: LabResult }) {
  return (
    <li className="card">
      <h2>{r.test}</h2>
      <p className="meta">{[r.hospital, `released ${formatDate(r.released_at)}`, r.number].filter(Boolean).join(' · ')}</p>
      {r.message && (
        <p className="success">
          <strong>From your clinician: </strong>
          {r.message}
        </p>
      )}
      {r.results.length > 0 && (
        <div className="scroll">
          <table className="lines">
            <thead>
              <tr>
                <th scope="col">Measured</th>
                <th scope="col">Your result</th>
                <th scope="col">Usual range</th>
              </tr>
            </thead>
            <tbody>
              {r.results.map((x, n) => (
                <tr key={n}>
                  <td>{x.name}</td>
                  <td>
                    {x.value} {x.unit}
                    {x.outside_range && <span className="badge warn">Outside the usual range</span>}
                  </td>
                  <td>{x.usual_range ?? 'Not given'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {r.culture && (
        <p>
          Culture: {r.culture.growth.replace(/_/g, ' ')}
          {r.culture.organisms.length > 0 && ` (${r.culture.organisms.join(', ')})`}
        </p>
      )}
    </li>
  );
}
