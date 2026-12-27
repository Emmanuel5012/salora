import { loadDemoAction, organizationAction } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Problem, safely, Table } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { label, when } from '@/lib/format';
import type { PlatformOrganization } from '@/lib/types';

export const metadata = { title: 'Organizations' };

function Actions({ o }: { o: PlatformOrganization }) {
  const demo = o.demo_expires_at !== null;
  const expired = demo && new Date(o.demo_expires_at as string).getTime() <= Date.now();
  const hidden = (action: string) => <><input type="hidden" name="id" value={o.id} /><input type="hidden" name="action" value={action} /></>;
  return (
    <>
      {demo && <ActionForm action={organizationAction} submit="Extend 72 hours" inline confirm="Give this demo a fresh 72 hours and make sure it is active?">{hidden('extend')}</ActionForm>}
      {o.status === 'suspended' && !expired && <ActionForm action={organizationAction} submit="Reactivate" inline>{hidden('reactivate')}</ActionForm>}
      {(o.status === 'verified' || o.status === 'pending') && <ActionForm action={organizationAction} submit="Suspend" danger inline confirm={`Suspend ${o.name}? Its people will be refused until it is reactivated. Nothing is deleted.`}>{hidden('suspend')}</ActionForm>}
    </>
  );
}

export default async function Page() {
  const v = await requireViewer();
  const loaded = await safely(async () => (await call<{ data: PlatformOrganization[] }>('GET', 'platform/organizations', { token: v.token })).data);
  return (
    <>
      <h1>Organizations</h1>
      <p className="lead">Every hospital and provider on the platform. Suspending an organization stops its people from using it; nothing is deleted and reactivating restores it. A demo organization is suspended automatically 72 hours after it is created or extended.</p>
      {loaded.ok && (
        <Card title="Demo hospital">
          <p>Fill the demo hospital before you show it to a client: people waiting, visits, laboratory work, bills, beds, emergencies and bookings, all invented. On a new day it finishes the old work and starts a new day. It can take a minute.</p>
          <p>As a platform administrator you do not see what patients book: that belongs to the hospital. To see it in the demo, sign in here as the demo receptionist and open Bookings, or open Appointments in the staff app.</p>
          <ActionForm action={loadDemoAction} submit="Load demo data" confirm="Load the demo data? The demo hospital is created if there is none, gets today's work and a fresh 72 hours. No other organization is touched.">
            <label className="checks"><input type="checkbox" name="new_password" value="1" /> Give the demo accounts a new password, and sign everyone out of the demo</label>
          </ActionForm>
        </Card>
      )}
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No organizations yet.</Empty> : (
        <Table name="Organizations" heads={['Name', 'Type', 'Status', 'Demo', 'Action']}>
          {loaded.data.map((o) => (
            <tr key={o.id}>
              <th scope="row">{o.name}</th>
              <td>{label(o.type)}</td>
              <td><Badge status={o.status} /></td>
              <td>{o.demo_expires_at ? (new Date(o.demo_expires_at).getTime() <= Date.now() ? <>Expired {when(o.demo_expires_at)}</> : <>Until {when(o.demo_expires_at)}</>) : ''}</td>
              <td><Actions o={o} /></td>
            </tr>
          ))}
        </Table>
      )}
    </>
  );
}
