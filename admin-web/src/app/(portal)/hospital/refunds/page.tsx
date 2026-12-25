import { recordBookingRefund } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { naira, when } from '@/lib/format';

export const metadata = { title: 'Booking refunds' };

interface Due { id: string; status: string; amount_minor: number; gateway: string; reference: string; note?: string | null; completed_at?: string | null; booking: string | null; name: string | null }

export default async function RefundsPage() {
  const v = await requireViewer();
  const loaded = await safely(async () => (await call<{ data: Due[] }>('GET', 'marketplace/booking-refunds', { token: v.token })).data);
  return (
    <>
      <h1>Booking refunds</h1>
      <p className="lead">Money paid online for bookings that did not go ahead. Salora does not send money back: return it from your payment provider&rsquo;s own site, then write its reference here. Patients see that the money is owed until you do.</p>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>Nothing to return.</Empty> : loaded.data.map((p) => (
        <Card key={p.id} title={`${naira(p.amount_minor)}: ${p.booking ?? 'booking'}`} actions={<Badge status={p.status} />}>
          <dl className="kv">
            <dt>Person</dt><dd>{p.name ?? 'removed'}</dd>
            <dt>Payment reference</dt><dd><code>{p.reference}</code> ({p.gateway})</dd>
            <dt>Paid</dt><dd>{when(p.completed_at)}</dd>
            {p.note && (<><dt>Note</dt><dd>{p.note}</dd></>)}
          </dl>
          {p.status === 'needs_review' ? <p>The amount received does not match the booking. Check it with your payment provider before doing anything.</p> : (
            <ActionForm action={recordBookingRefund} submit="I have returned this money" confirm={`Record that ${naira(p.amount_minor)} was returned? This cannot be undone.`}>
              <input type="hidden" name="id" value={p.id} />
              <Field name="reference" label="Reference of the refund" required autoComplete="off" />
            </ActionForm>
          )}
        </Card>
      ))}
    </>
  );
}
