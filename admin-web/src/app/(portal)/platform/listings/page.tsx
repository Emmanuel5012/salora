import { reviewListing, setSettlementAccount } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { label } from '@/lib/format';
import { pick } from '@/lib/scopes';

export const metadata = { title: 'Marketplace listings' };

interface Listing { id: string; display_name: string; facility_type: string; status: string; city: string; state: string; phone: string | null; verified: boolean; online_booking: boolean; settlement_account: string | null; review_note?: string | null }
const STATUSES = ['pending_review', 'published', 'suspended', 'rejected', 'draft'] as const;

export default async function ListingsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const v = await requireViewer();
  const status = pick(STATUSES, (await searchParams).status) ?? 'published';
  const loaded = await safely(async () => (await call<{ data: Listing[] }>('GET', 'platform/marketplace/profiles', { token: v.token, query: { status } })).data);
  return (
    <>
      <h1>Marketplace listings</h1>
      <p className="lead">Listings of hospitals that run on Salora itself. Externally hosted hospitals are under Provider profiles.</p>
      <nav aria-label="Filter by status" className="row">
        {STATUSES.map((s) => <a key={s} href={`/platform/listings?status=${s}`} aria-current={status === s ? 'true' : undefined}>{label(s)}</a>)}
      </nav>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No listings with status {label(status).toLowerCase()}.</Empty> : loaded.data.map((p) => (
        <Card key={p.id} title={p.display_name} actions={<Badge status={p.status} />}>
          <dl className="kv">
            <dt>Type</dt><dd>{label(p.facility_type)}{p.verified && ', verified'}</dd>
            <dt>Place</dt><dd>{p.city}, {p.state}</dd>
            <dt>Phone</dt><dd>{p.phone ?? 'not given'}</dd>
            <dt>Online booking</dt><dd>{p.online_booking ? 'On' : 'Off'}</dd>
            {p.review_note && (<><dt>Last note</dt><dd>{p.review_note}</dd></>)}
          </dl>
          {status === 'published' && (
            <ActionForm action={setSettlementAccount} submit="Save account" confirm="Money patients pay for bookings will go to this account. Have you checked it with the hospital by phone?">
              <input type="hidden" name="id" value={p.id} />
              <label className="field">
                <span>Payment account of the hospital</span>
                <input name="settlement_account" maxLength={60} autoComplete="off" defaultValue={p.settlement_account ?? ''} />
                <small>The hospital&rsquo;s own subaccount code at the payment provider. Empty means patients pay at the hospital.</small>
              </label>
            </ActionForm>
          )}
          {status === 'pending_review' && (
            <ActionForm action={reviewListing} submit="Approve" inline>
              <input type="hidden" name="id" value={p.id} /><input type="hidden" name="action" value="approve" />
              <label className="checks"><input type="checkbox" name="verified" value="1" defaultChecked={p.verified} /> Mark as verified</label>
            </ActionForm>
          )}
          {status === 'suspended' && <ActionForm action={reviewListing} submit="Reinstate" inline><input type="hidden" name="id" value={p.id} /><input type="hidden" name="action" value="reinstate" /></ActionForm>}
          {(status === 'pending_review' || status === 'published') && (
            <ActionForm action={reviewListing} submit={status === 'published' ? 'Suspend' : 'Reject'} danger inline>
              <input type="hidden" name="id" value={p.id} /><input type="hidden" name="action" value={status === 'published' ? 'suspend' : 'reject'} />
              <Field name="note" label="Note to the hospital" required />
            </ActionForm>
          )}
        </Card>
      ))}
    </>
  );
}
