import { attachBooking, decideBooking } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Problem, safely } from '@/components/ui';
import { call, segment } from '@/lib/api';
import { can, requireViewer, seesBookings } from '@/lib/auth';
import { label, naira, when } from '@/lib/format';

export const metadata = { title: 'Bookings' };

interface BookingRow {
  id: string;
  reference: string;
  status: string;
  requester_name: string;
  phone: string;
  note?: string | null;
  preferred_date: string;
  preferred_window: string;
  confirmed_for?: string | null;
  decision_note?: string | null;
  created_at: string;
  // Only for a set time picked by a patient with an account:
  slot_id?: string | null;
  slot_starts_at?: string | null;
  pay_before?: string | null;
  price_minor?: number | null;
  appointment_id?: string | null;
  service?: string | null;
  date_of_birth?: string | null;
  sex?: string | null;
  payment?: { status: string; amount_minor: number } | null;
}
interface Match { patient_id: string; mrn: string; name: string; date_of_birth: string; reasons: string[] }

const FILTERS = ['new', 'unpaid', 'confirmed', 'declined', 'cancelled', 'expired'] as const;
const PAYMENT: Record<string, string> = { succeeded: 'Paid', refund_due: 'Paid: to be returned', refunded: 'Paid and returned', needs_review: 'Needs checking: the amount does not match' };

export default async function BookingsPage({ searchParams }: { searchParams: Promise<{ status?: string; match?: string }> }) {
  const v = await requireViewer();
  const manage = can(v, 'marketplace.manage');
  const attach = can(v, 'appointments.manage') && can(v, 'patients.view');
  const sp = await searchParams;
  const status = (FILTERS as readonly string[]).includes(sp.status ?? '') ? sp.status! : 'new';
  const loaded = await safely(async () => (await call<{ data: BookingRow[] }>('GET', 'marketplace/booking-requests', { token: v.token, query: { status } })).data);
  // Looking for matching patient records is done for one booking at a time, when someone asks: each look is written to the audit trail.
  const open = attach && loaded.ok ? loaded.data.find((r) => r.id === sp.match) : undefined;
  const matches = open ? await safely(async () => (await call<{ data: Match[] }>('GET', `marketplace/booking-requests/${segment(open.id)}/patient-matches`, { token: v.token })).data) : null;

  return (
    <>
      <h1>Bookings</h1>
      <p className="lead">
        {manage
          ? 'Requests from the public website, and set times booked by patients with an account. Confirming a request gives the person a time; for a set time you then say which patient it is, which makes the appointment.'
          : 'Set times booked by patients with an account. Confirm the time, then say which patient it is: that makes the appointment.'}{' '}
        Details here are personal: do not copy them elsewhere.
      </p>
      <nav aria-label="Filter by status" className="row">
        {FILTERS.map((f) => (
          <a key={f} href={`/hospital/bookings?status=${f}`} className={f === status ? 'btn' : 'btn quiet'} aria-current={f === status ? 'page' : undefined}>{f === 'unpaid' ? 'Waiting for payment' : label(f)}</a>
        ))}
      </nav>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>Nothing here.</Empty> : loaded.data.map((r) => {
        const set = Boolean(r.slot_id);
        return (
          <Card key={r.id} title={`${r.reference}: ${r.requester_name}`} actions={<Badge status={r.status} />}>
            <dl className="kv">
              {set ? (<><dt>Time</dt><dd><strong>{when(r.slot_starts_at)}</strong></dd></>) : (<><dt>Wants</dt><dd>{r.preferred_date}, {label(r.preferred_window)}</dd></>)}
              {r.service && (<><dt>For</dt><dd>{r.service}</dd></>)}
              <dt>Phone</dt><dd>{r.phone}</dd>
              {r.date_of_birth && (<><dt>Born</dt><dd>{r.date_of_birth}{r.sex && `, ${r.sex}`}</dd></>)}
              {set && (<><dt>Payment</dt><dd>{r.payment ? `${naira(r.payment.amount_minor)}. ${PAYMENT[r.payment.status] ?? 'Not paid yet'}` : r.price_minor ? `${naira(r.price_minor)}. Not paid` : 'Pays at the hospital'}</dd></>)}
              {r.status === 'unpaid' && r.pay_before && (<><dt>Kept until</dt><dd>{when(r.pay_before)}</dd></>)}
              {r.note && (<><dt>Note</dt><dd>{r.note}</dd></>)}
              <dt>Requested</dt><dd>{when(r.created_at)}</dd>
              {!set && r.confirmed_for && (<><dt>Confirmed for</dt><dd>{when(r.confirmed_for)}</dd></>)}
              {r.decision_note && (<><dt>Your note</dt><dd>{r.decision_note}</dd></>)}
            </dl>
            {seesBookings(v) && r.status === 'new' && (
              <>
                <ActionForm action={decideBooking} submit={set ? 'Confirm this time' : 'Confirm the time you offer'}>
                  <input type="hidden" name="id" value={r.id} /><input type="hidden" name="decision" value="confirm" />
                  {set ? <input type="hidden" name="set_time" value="1" /> : <label className="field"><span>Date and time you are offering</span><input name="confirmed_for" type="datetime-local" required /></label>}
                  <label className="field"><span>Message (optional)</span><input name="note" maxLength={300} /></label>
                </ActionForm>
                <ActionForm action={decideBooking} submit="Decline" danger confirm={`Decline this booking? The person is told it could not be accepted.${r.payment?.status === 'succeeded' ? ' They have paid: your hospital must return the money.' : ''}`}>
                  <input type="hidden" name="id" value={r.id} /><input type="hidden" name="decision" value="decline" />
                  <label className="field"><span>Reason the person can read (no medical detail)</span><input name="note" maxLength={300} /></label>
                </ActionForm>
              </>
            )}
            {set && r.status === 'confirmed' && !r.appointment_id && (
              <ActionForm action={decideBooking} submit="Call off this booking" danger confirm={`Call off this booking? The person is told, and the time opens for others.${r.payment?.status === 'succeeded' ? ' They have paid: your hospital must return the money.' : ''}`}>
                <input type="hidden" name="id" value={r.id} /><input type="hidden" name="decision" value="decline" />
                <label className="field"><span>Reason the person can read (no medical detail)</span><input name="note" maxLength={300} /></label>
              </ActionForm>
            )}
            {set && r.status === 'confirmed' && (r.appointment_id ? <p>The appointment is made.</p> : !attach ? <p>Reception still has to say which patient this is.</p> : r.id !== open?.id ? (
              <p><a className="btn" href={`/hospital/bookings?status=confirmed&match=${r.id}`}>Say which patient this is</a></p>
            ) : (
              <section aria-label={`Patient for ${r.reference}`}>
                <h3>Which patient is this?</h3>
                <p>The name and date of birth were typed by the person and have not been checked. Check their ID when they come.</p>
                {matches && !matches.ok && <Problem error={matches.error} />}
                {matches?.ok && matches.data.length === 0 && <Empty>No similar patient is registered.</Empty>}
                {matches?.ok && matches.data.map((m) => (
                  <ActionForm key={m.patient_id} action={attachBooking} submit="This is the patient" inline>
                    <input type="hidden" name="id" value={r.id} /><input type="hidden" name="mrn" value={m.mrn} />
                    <span><strong>{m.name}</strong>, {m.mrn}, born {m.date_of_birth}{m.reasons.length > 0 && ` (${m.reasons.map((x) => x.replace(/_/g, ' ')).join(', ')})`}</span>
                  </ActionForm>
                ))}
                <ActionForm action={attachBooking} submit="Use this patient number" inline>
                  <input type="hidden" name="id" value={r.id} />
                  <label className="field"><span>Patient number</span><input name="mrn" maxLength={30} required autoComplete="off" /></label>
                </ActionForm>
                {can(v, 'patients.register') && (
                  <ActionForm action={attachBooking} submit="Register a new patient">
                    <input type="hidden" name="id" value={r.id} /><input type="hidden" name="register_new" value="1" />
                    {matches?.ok && matches.data.length > 0 && <label className="checks"><input type="checkbox" name="confirm_not_duplicate" value="1" /> None of the patients above is this person</label>}
                  </ActionForm>
                )}
              </section>
            ))}
          </Card>
        );
      })}
    </>
  );
}
