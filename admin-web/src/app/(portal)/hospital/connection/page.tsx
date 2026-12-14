import { retireCredential, registerWebhook, resolveConflict, rotateCredential, rotateWebhookSecret } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { can, requireViewer } from '@/lib/auth';
import { age, label, when } from '@/lib/format';
import type { Conflict, Connection, EventRow } from '@/lib/types';

export const metadata = { title: 'Platform connection' };

export default async function ConnectionPage() {
  const v = await requireViewer();
  const manage = can(v, 'integrations.manage');
  const loaded = await safely(async () => {
    const connections = (await call<{ data: Connection[] }>('GET', 'integrations/connections', { token: v.token })).data;
    const conflicts = (await call<{ data: Conflict[] }>('GET', 'integrations/conflicts', { token: v.token })).data;
    const events = await Promise.all(connections.map(async (c) => [c.id, (await call<{ data: EventRow[] }>('GET', `integrations/connections/${c.id}/events`, { token: v.token })).data] as const));
    return { connections, conflicts, events: new Map(events) };
  });

  return (
    <>
      <h1>Connection to the central platform</h1>
      <p className="lead">How this hospital talks to the Salora marketplace: its health, what is waiting to be delivered, and the credentials it uses. Patient details are never shown here.</p>
      {!loaded.ok ? <Problem error={loaded.error} /> : <Body data={loaded.data} manage={manage} />}
    </>
  );
}

function Body({ data, manage }: { data: { connections: Connection[]; conflicts: Conflict[]; events: Map<string, EventRow[]> }; manage: boolean }) {
  if (data.connections.length === 0) return <Empty>This hospital has no connection to the central platform. The platform operator creates one when the hospital joins the marketplace.</Empty>;
  return (
    <>
      {data.connections.map((c) => (
        <Card key={c.id} title={`Connection ${c.client_id}`} actions={<Badge status={c.status} />}>
          <dl className="kv">
            <dt>Transport</dt><dd>{label(c.transport)}</dd>
            <dt>Last heartbeat</dt><dd>{c.last_heartbeat_at ? <>{age(c.last_heartbeat_at)} <small>({when(c.last_heartbeat_at)})</small></> : 'never'}</dd>
            <dt>Last successful exchange</dt><dd>{when(c.last_success_at)}</dd>
            <dt>Software version</dt><dd>{c.software_version ?? 'not reported'}</dd>
            <dt>Waiting to deliver</dt><dd>{c.open_events} events (queue reported by the hospital: {c.queue_depth ?? 0})</dd>
            <dt>Open conflicts</dt><dd>{c.open_conflicts}</dd>
            <dt>Permissions</dt><dd>{c.scopes.join(', ')}</dd>
            {c.suspended_reason && (<><dt>Suspended because</dt><dd>{c.suspended_reason}</dd></>)}
          </dl>
          {c.status === 'offline' && <p className="msg bad">The platform has not heard from this hospital for a while. Public booking requests are paused until it reconnects.</p>}
          {c.status === 'degraded' && <p className="msg bad">Heartbeats are late. Check the connector and the hospital's internet connection.</p>}

          <h3>Credentials</h3>
          <table>
            <thead><tr><th>Key</th><th>Kind</th><th>Status</th><th>Last used</th><th><span className="sr">Action</span></th></tr></thead>
            <tbody>
              {c.credentials.map((k) => (
                <tr key={k.key_id}>
                  <td><code>{k.key_id}</code></td><td>{label(k.kind)}</td><td><Badge status={k.status} /></td><td>{when(k.last_used_at)}</td>
                  <td>{manage && (k.status === 'active' || k.status === 'next') && c.credentials.filter((x) => x.status !== 'retired').length > 1 && (
                    <ActionForm action={retireCredential} submit="Retire" danger inline confirm="Retire this credential? Anything still using it stops working.">
                      <input type="hidden" name="id" value={c.id} /><input type="hidden" name="key_id" value={k.key_id} />
                    </ActionForm>
                  )}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {manage && (
            <ActionForm action={rotateCredential} submit="Create a new credential" disabled={c.credentials.some((k) => k.status === 'next')} disabledHint="A new credential is already waiting. Switch the connector to it, then retire the old one, or retire the new one." confirm="Create a new credential? Both work until you retire the old one.">
              <input type="hidden" name="id" value={c.id} />
            </ActionForm>
          )}

          <h3>Webhook</h3>
          {c.webhook ? <p>Delivering to <code>{c.webhook.url}</code> <Badge status={c.webhook.status} /> (last delivery {when(c.webhook.last_delivery_at)})</p> : <Empty>No webhook. This connection collects its events by asking for them (pull).</Empty>}
          {manage && (
            <details>
              <summary>{c.webhook ? 'Change the webhook' : 'Register a webhook'}</summary>
              <ActionForm action={registerWebhook} submit="Save webhook">
                <input type="hidden" name="id" value={c.id} />
                <Field name="url" label="HTTPS address" type="url" required placeholder="https://hospital.example.ng/salora/events" hint="Must be https. Redirects are not followed." />
              </ActionForm>
              {c.webhook && (
                <ActionForm action={rotateWebhookSecret} submit="Rotate the signing secret" confirm="Create a new signing secret? Both sign until the old one is retired.">
                  <input type="hidden" name="id" value={c.id} />
                </ActionForm>
              )}
            </details>
          )}

          <h3>Recent events</h3>
          <Events rows={data.events.get(c.id) ?? []} />
        </Card>
      ))}

      <Card title="Conflicts and undelivered events">
        {data.conflicts.length === 0 ? <Empty>Nothing needs attention.</Empty> : (
          <table>
            <thead><tr><th>Kind</th><th>What happened</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
              {data.conflicts.map((x) => (
                <tr key={x.id}>
                  <td>{label(x.kind)}<br /><small>{when(x.created_at)}</small></td>
                  <td>{x.local_summary ?? ''} {x.remote_summary ?? ''}{x.resolution_note && <><br /><small>Resolved: {x.resolution_note}</small></>}</td>
                  <td><Badge status={x.status} /></td>
                  <td>{manage && x.status === 'open' && (
                    <ActionForm action={resolveConflict} submit="Resolve" inline>
                      <input type="hidden" name="id" value={x.id} />
                      <Field name="note" label="What you did" required />
                      {x.kind === 'dead_letter' && <label className="checks"><input type="checkbox" name="retry" value="1" /> Try delivering it again</label>}
                    </ActionForm>
                  )}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Card>
    </>
  );
}

function Events({ rows }: { rows: EventRow[] }) {
  if (rows.length === 0) return <Empty>No events yet.</Empty>;
  return (
    <table>
      <thead><tr><th>#</th><th>Type</th><th>Status</th><th>Attempts</th><th>When</th><th>Last error</th></tr></thead>
      <tbody>
        {rows.slice(0, 25).map((e) => (
          <tr key={e.id}><td>{e.sequence}</td><td>{e.type}</td><td><Badge status={e.status} /></td><td>{e.attempts}</td><td>{when(e.occurred_at)}</td><td>{e.last_error ?? ''}</td></tr>
        ))}
      </tbody>
    </table>
  );
}
