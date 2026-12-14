import { connectionAction, createConnection, setScopes } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { age, label } from '@/lib/format';
import { CONNECTION_STATUSES, SCOPES, TRANSPORTS, pick } from '@/lib/scopes';
import type { Connection } from '@/lib/types';

export const metadata = { title: 'Connections' };

export default async function Page({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const v = await requireViewer();
  const status = pick(CONNECTION_STATUSES, (await searchParams).status);
  const loaded = await safely(async () => (await call<{ data: Connection[] }>('GET', 'platform/integrations/connections', { token: v.token, query: { status } })).data);

  return (
    <>
      <h1>Hospital connections</h1>
      <p className="lead">Each externally hosted hospital reaches the marketplace through one approved connection. The platform decides what it may do and never sees its secrets or any patient detail.</p>
      <nav aria-label="Filter by status" className="row">
        <a href="/platform/connections">All</a>
        {CONNECTION_STATUSES.map((s) => <a key={s} href={`/platform/connections?status=${s}`} aria-current={status === s ? 'true' : undefined}>{label(s)}</a>)}
      </nav>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No connections{status ? ` with status ${label(status).toLowerCase()}` : ''}.</Empty> : loaded.data.map((c) => (
        <Card key={c.id} title={c.client_id} actions={<Badge status={c.status} />}>
          <dl className="kv">
            <dt>Organization</dt><dd><code>{c.organization_id}</code></dd>
            <dt>Transport</dt><dd>{label(c.transport)}{c.mtls_required && ', client certificate required'}</dd>
            <dt>Heartbeat</dt><dd>{age(c.last_heartbeat_at)}</dd>
            <dt>Open events / conflicts</dt><dd>{c.open_events} / {c.open_conflicts}</dd>
            <dt>Credentials</dt><dd>{c.credentials.filter((k) => k.status === 'active').length} active</dd>
            {c.suspended_reason && (<><dt>Suspended because</dt><dd>{c.suspended_reason}</dd></>)}
          </dl>
          {c.status !== 'revoked' && (
            <details>
              <summary>Permissions ({c.scopes.length})</summary>
              <ActionForm action={setScopes} submit="Save permissions">
                <input type="hidden" name="id" value={c.id} />
                <ScopeBoxes selected={c.scopes} />
              </ActionForm>
            </details>
          )}
          <div className="row">
            {c.status === 'suspended' && <ActionForm action={connectionAction} submit="Reinstate" inline><input type="hidden" name="id" value={c.id} /><input type="hidden" name="action" value="reinstate" /></ActionForm>}
            {c.status !== 'suspended' && c.status !== 'revoked' && (
              <ActionForm action={connectionAction} submit="Suspend" danger inline confirm="Suspend this connection? The hospital stops being able to exchange anything.">
                <input type="hidden" name="id" value={c.id} /><input type="hidden" name="action" value="suspend" /><Field name="reason" label="Reason" required />
              </ActionForm>
            )}
            {c.status !== 'revoked' && (
              <ActionForm action={connectionAction} submit="Revoke" danger inline confirm="Revoke this connection for good? It cannot be reinstated; a new one must be created.">
                <input type="hidden" name="id" value={c.id} /><input type="hidden" name="action" value="revoke" />
              </ActionForm>
            )}
          </div>
        </Card>
      ))}

      <Card title="Create a connection">
        <ActionForm action={createConnection} submit="Create connection">
          <Field name="organization_id" label="Organization id" required hint="The 26-character id of the hospital's organization." />
          <label className="field"><span>Transport</span><select name="transport" required>{TRANSPORTS.map((t) => <option key={t} value={t}>{label(t)}</option>)}</select></label>
          <ScopeBoxes selected={['profile:write', 'catalogue:write', 'availability:write', 'events:read', 'bookings:read', 'bookings:write', 'health:write']} />
          <label className="checks"><input type="checkbox" name="mtls_required" value="1" /> Require a client certificate (mTLS)</label>
        </ActionForm>
      </Card>
    </>
  );
}

function ScopeBoxes({ selected }: { selected: string[] }) {
  return (
    <fieldset className="checks">
      <legend>What this connection may do</legend>
      {SCOPES.map((s) => <label key={s}><input type="checkbox" name="scopes" value={s} defaultChecked={selected.includes(s)} /> {s}</label>)}
    </fieldset>
  );
}
