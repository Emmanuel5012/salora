import { decideBooking } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { can, requireViewer } from '@/lib/auth';
import { label, when } from '@/lib/format';

export const metadata = { title: 'Booking requests' };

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
}

const FILTERS = ['new', 'confirmed', 'declined', 'cancelled', 'expired'] as const;

export default async function BookingsPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const v = await requireViewer();
  const manage = can(v, 'marketplace.manage');
  const sp = await searchParams;
  const status = (FILTERS as readonly string[]).includes(sp.status ?? '') ? sp.status! : 'new';
  const loaded = await safely(async () => (await call<{ data: BookingRow[] }>('GET', 'marketplace/booking-requests', { token: v.token, query: { status } })).data);

  return (
    <>
      <h1>Booking requests</h1>
      <p className="lead">Requests people made on the public website. Confirming does not create a patient or an appointment: it gives the person a time. Details here are personal: do not copy them elsewhere.</p>
      <nav aria-label="Filter by status" className="row">
        {FILTERS.map((f) => (
          <a key={f} href={`/hospital/bookings?status=${f}`} className={f === status ? 'btn' : 'btn quiet'} aria-current={f === status ? 'page' : undefined}>{label(f)}</a>
        ))}
      </nav>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No {status} requests.</Empty> : loaded.data.map((r) => (
        <Card key={r.id} title={`${r.reference}: ${r.requester_name}`} actions={<Badge status={r.status} />}>
          <dl className="kv">
            <dt>Phone</dt><dd>{r.phone}</dd>
            <dt>Wants</dt><dd>{r.preferred_date}, {label(r.preferred_window)}</dd>
            {r.note && (<><dt>Note</dt><dd>{r.note}</dd></>)}
            <dt>Requested</dt><dd>{when(r.created_at)}</dd>
            {r.confirmed_for && (<><dt>Confirmed for</dt><dd>{when(r.confirmed_for)}</dd></>)}
            {r.decision_note && (<><dt>Your note</dt><dd>{r.decision_note}</dd></>)}
          </dl>
          {manage && r.status === 'new' && (
            <>
              <ActionForm action={decideBooking} submit="Confirm this time">
                <input type="hidden" name="id" value={r.id} /><input type="hidden" name="decision" value="confirm" />
                <label className="field"><span>Date and time you are offering</span><input name="confirmed_for" type="datetime-local" required /></label>
                <label className="field"><span>Message (optional)</span><input name="note" maxLength={300} /></label>
              </ActionForm>
              <ActionForm action={decideBooking} submit="Decline" danger confirm="Decline this request? The person is told it could not be accepted.">
                <input type="hidden" name="id" value={r.id} /><input type="hidden" name="decision" value="decline" />
                <label className="field"><span>Reason the person can read (no medical detail)</span><input name="note" maxLength={300} /></label>
              </ActionForm>
            </>
          )}
        </Card>
      ))}
    </>
  );
}
