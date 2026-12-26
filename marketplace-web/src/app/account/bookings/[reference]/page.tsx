import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { AccountPage, PaymentLine } from '@/components/account';
import { DateTile } from '@/components/date-tile';
import { CancelButton, CheckPaymentButton, PayButton } from '@/components/account-forms';
import { Problem } from '@/components/problem';
import { StepsLine } from '@/components/steps-line';
import { formatTime, REFERENCE, visitStatus, visitSteps } from '@/lib/account';
import { ApiError } from '@/lib/api';
import { formatDateTime, formatNaira, prettyPhone, telHref } from '@/lib/format';
import { signInHref } from '@/lib/next-path';
import { booking, checkPayment } from '@/lib/patient-api';
import type { Visit } from '@/lib/patient-types';
import { asPatient, getToken } from '@/lib/session';

export const metadata: Metadata = { title: 'Your booking' };

type Props = { params: Promise<{ reference: string }>; searchParams: Promise<Record<string, string | string[] | undefined>> };

export default async function BookingPage({ params, searchParams }: Props) {
  const { reference } = await params;
  if (!REFERENCE.test(reference)) notFound();
  const here = `/account/bookings/${reference}`;
  // The payment page adds these when it sends someone back. They are only a reason to ask the API; they prove nothing.
  const raw = await searchParams;
  const back = Boolean(raw.trxref ?? raw.reference);

  // Someone who paid from the phone app arrives here in a browser that is not signed in.
  if (back && !(await getToken())) {
    return (
      <div className="narrow">
        <h1>Back from the payment page</h1>
        <p>If you were booking in the Salora app, go back to the app now. It will check your payment.</p>
        <p>
          If you were using this website, <Link href={signInHref(here)}>sign in</Link> to see your booking.
        </p>
      </div>
    );
  }

  let v: Visit;
  let trouble: unknown = null;
  try {
    v = await asPatient(here, (who) => booking(who, reference));
    if (back && v.payment?.status === 'unpaid') {
      try {
        v = await asPatient(here, (who) => checkPayment(who, reference));
      } catch (e) {
        if (!(e instanceof ApiError)) throw e;
        trouble = e;
      }
    }
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    if (e.isNotFound) notFound();
    return (
      <AccountPage title="Your booking">
        <Problem error={e} />
      </AccountPage>
    );
  }

  const s = visitStatus(v.status);
  const mustPay = v.status === 'unpaid' && v.payment?.status === 'unpaid';
  return (
    <AccountPage title="Your booking">
      {trouble !== null && <Problem error={trouble} />}
      <div className="panel">
        <StepsLine steps={visitSteps(v.status, !!v.payment && v.payment.status !== 'at_hospital')} label="Where this booking is" />
        <div className="card-top" style={{ marginBottom: '1.25rem' }}>
          {v.starts_at && <DateTile iso={v.starts_at} />}
          <div>
            <h2 style={{ margin: '0 0 0.4rem' }}>{v.starts_at ? formatDateTime(v.starts_at) : 'Time not set'}</h2>
            <span className={`badge ${s.tone}`}>{s.label}</span>
          </div>
        </div>
        <dl className="facts two">
          <div>
            <dt>Where</dt>
            <dd>
              {v.hospital.slug ? <Link href={`/facilities/${v.hospital.slug}`}>{v.hospital.name}</Link> : v.hospital.name}
              {v.hospital.address && <span className="hint">{v.hospital.address}</span>}
              {v.hospital.phone && <a href={telHref(v.hospital.phone)}>{prettyPhone(v.hospital.phone)}</a>}
            </dd>
          </div>
          {v.service && (
            <div>
              <dt>For</dt>
              <dd>{v.service}</dd>
            </div>
          )}
          {v.doctor && (
            <div>
              <dt>With</dt>
              <dd>{v.doctor}</dd>
            </div>
          )}
          <div>
            <dt>Payment</dt>
            <dd>
              <PaymentLine v={v} />
            </dd>
          </div>
          <div>
            <dt>Reference</dt>
            <dd>{reference}</dd>
          </div>
        </dl>
        {v.message && (
          <p className="notice">
            <strong>From the hospital: </strong>
            {v.message}
          </p>
        )}
        {mustPay && v.payment?.amount_minor && (
          <div style={{ marginTop: '1rem' }}>
            {v.payment.pay_before && <p>This time is kept for you until {formatTime(v.payment.pay_before)}. The money goes to the hospital.</p>}
            <div className="actions">
              <PayButton reference={reference} amount={formatNaira(v.payment.amount_minor)} />
              {back && <CheckPaymentButton reference={reference} />}
            </div>
          </div>
        )}
      </div>
      {v.can_cancel && (
        <details className="quiet" style={{ marginTop: '1.5rem' }}>
          <summary>Cancel this booking</summary>
          <p>Your time is given to someone else.{v.payment?.status === 'paid' ? ' The hospital returns your money itself; ask them how long it takes.' : ''}</p>
          <CancelButton reference={reference} />
        </details>
      )}
    </AccountPage>
  );
}
