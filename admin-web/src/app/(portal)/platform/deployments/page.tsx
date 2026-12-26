import { Badge, Card, Empty, Problem, safely, Table } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { label, when } from '@/lib/format';
import type { PlatformDeployment } from '@/lib/types';

export const metadata = { title: 'Deployments' };

export default async function Page() {
  const v = await requireViewer();
  const loaded = await safely(async () => (await call<{ data: PlatformDeployment[] }>('GET', 'platform/deployments', { token: v.token })).data);
  return (
    <>
      <h1>Deployments</h1>
      <p className="lead">The instances that host hospitals: shared cloud, dedicated cloud or on-premises. Read-only here.</p>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No deployment instances are registered.</Empty> : loaded.data.map((d) => (
        <Card key={d.id} title={d.name} actions={<Badge status={d.status} />}>
          <dl className="kv">
            <dt>Model</dt><dd>{label(d.model)}</dd>
            <dt>Region</dt><dd>{d.region ?? 'not set'}</dd>
            <dt>Software version</dt><dd>{d.software_version ?? 'not reported'}</dd>
            <dt>Last seen</dt><dd>{when(d.last_seen_at)}</dd>
            <dt>Hospitals / active domains</dt><dd>{d.organizations} / {d.active_domains}</dd>
          </dl>
          {d.environments.length > 0 && (
            <Table name="Environments" heads={['Environment', 'Address', 'Version', 'Status']}>{d.environments.map((e) => <tr key={e.id}><th scope="row">{label(e.kind)}</th><td>{e.base_url}</td><td>{e.version ?? ''}</td><td><Badge status={e.status} /></td></tr>)}
            </Table>
          )}
        </Card>
      ))}
    </>
  );
}
