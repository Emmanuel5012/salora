import { platformDomainAction } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { label, when } from '@/lib/format';
import { DOMAIN_STATUSES, pick } from '@/lib/scopes';
import type { Domain } from '@/lib/types';

export const metadata = { title: 'Domains' };

export default async function Page({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const v = await requireViewer();
  const sp = await searchParams;
  const status = pick(DOMAIN_STATUSES, sp.status);
  const q = typeof sp.q === 'string' ? sp.q.slice(0, 100) : undefined;
  const loaded = await safely(async () => (await call<{ data: Domain[] }>('GET', 'platform/domains', { token: v.token, query: { status, q } })).data);

  return (
    <>
      <h1>Domains</h1>
      <p className="lead">Every hospital domain on the platform, with its certificate state. Suspending a domain stops it being served; the hospital sees the reason.</p>
      <form method="get" className="inline-form">
        <Field name="q" label="Hostname contains" />
        <label className="field"><span>Status</span><select name="status" defaultValue={status ?? ''}><option value="">Any</option>{DOMAIN_STATUSES.map((s) => <option key={s} value={s}>{label(s)}</option>)}</select></label>
        <button className="btn quiet" type="submit">Filter</button>
      </form>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No domains match.</Empty> : (
        <table>
          <thead><tr><th>Hostname</th><th>Hospital</th><th>Status</th><th>Certificate</th><th>Action</th></tr></thead>
          <tbody>
            {loaded.data.map((d) => (
              <tr key={d.id}>
                <td>{d.hostname}<br /><small>{label(d.purpose)}</small></td>
                <td>{d.organization_name ?? d.organization_id}</td>
                <td><Badge status={d.status} />{d.suspended_reason && <><br /><small>{d.suspended_reason}</small></>}</td>
                <td>{label(d.certificate_status ?? 'unknown')}{d.certificate_expires_at && <><br /><small>until {when(d.certificate_expires_at)}</small></>}</td>
                <td>
                  {d.status === 'suspended' ? (
                    <ActionForm action={platformDomainAction} submit="Reinstate" inline><input type="hidden" name="id" value={d.id} /><input type="hidden" name="action" value="reinstate" /></ActionForm>
                  ) : d.status === 'active' ? (
                    <ActionForm action={platformDomainAction} submit="Suspend" danger inline confirm="Suspend this domain?">
                      <input type="hidden" name="id" value={d.id} /><input type="hidden" name="action" value="suspend" /><Field name="reason" label="Reason" required />
                    </ActionForm>
                  ) : null}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </>
  );
}
