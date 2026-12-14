import { addDomain, domainAction } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, DnsInstructions, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { can, requireViewer } from '@/lib/auth';
import { label, when } from '@/lib/format';
import type { Deployment, Domain, Entitlement } from '@/lib/types';

export const metadata = { title: 'Deployment and domains' };

const PURPOSES = ['staff_portal', 'patient_portal', 'appointments', 'public_profile'];

export default async function DeploymentPage() {
  const v = await requireViewer();
  const manage = can(v, 'domains.manage');
  const loaded = await safely(async () => ({
    deployment: (await call<{ data: Deployment }>('GET', 'deployment', { token: v.token })).data,
    domains: (await call<{ data: Domain[] }>('GET', 'domains', { token: v.token })).data,
    package: await call<{ data: Entitlement }>('GET', 'organization/entitlements', { token: v.token }).then((r) => r.data, () => null),
  }));

  return (
    <>
      <h1>Deployment and domains</h1>
      <p className="lead">Where this hospital runs and which web addresses belong to it. A domain is live only after ownership, routing and certificate checks all pass.</p>
      {!loaded.ok ? <Problem error={loaded.error} /> : (
        <>
          <Card title="Deployment">
            <dl className="kv">
              <dt>Model</dt><dd>{label(loaded.data.deployment.model)}</dd>
              <dt>Roles</dt><dd>{loaded.data.deployment.roles.join(', ')}</dd>
              {loaded.data.deployment.instance && (<>
                <dt>Instance</dt><dd>{loaded.data.deployment.instance.name} ({loaded.data.deployment.instance.region ?? 'region not set'}) <Badge status={loaded.data.deployment.instance.status} /></dd>
                <dt>Software version</dt><dd>{loaded.data.deployment.instance.software_version ?? 'not reported'}</dd>
                <dt>Last seen</dt><dd>{when(loaded.data.deployment.instance.last_seen_at)}</dd>
              </>)}
              <dt>Active domains</dt><dd>{loaded.data.deployment.domains}</dd>
            </dl>
          </Card>

          {loaded.data.package && <PackageCard e={loaded.data.package} />}

          <Card title="Domains">
            {loaded.data.domains.length === 0 ? <Empty>No domains yet.</Empty> : loaded.data.domains.map((d) => <DomainRow key={d.id} d={d} manage={manage} />)}
          </Card>

          {manage && (
            <Card title="Add a domain">
              <ActionForm action={addDomain} submit="Add domain">
                <Field name="hostname" label="Hostname" required placeholder="portal.yourhospital.ng" hint="A name you control. You will be asked to prove it with a DNS record." />
                <label className="field"><span>Use</span>
                  <select name="purpose" required>{PURPOSES.map((p) => <option key={p} value={p}>{label(p)}</option>)}</select>
                </label>
                <label className="field"><span>Certificate</span>
                  <select name="certificate_mode"><option value="">Default</option><option value="managed">Managed by Salora</option><option value="manual">I will install my own</option></select>
                </label>
              </ActionForm>
            </Card>
          )}
        </>
      )}
    </>
  );
}

function DomainRow({ d, manage }: { d: Domain; manage: boolean }) {
  const pending = d.status === 'pending_verification' || d.status === 'ownership_verified' || d.status === 'certificate_pending' || d.status === 'failed';
  return (
    <article className="card">
      <header className="card-head">
        <h3>{d.hostname}{d.is_primary && ' (primary)'}</h3>
        <Badge status={d.status} />
      </header>
      <dl className="kv">
        <dt>Use</dt><dd>{label(d.purpose)}</dd>
        <dt>Ownership proved</dt><dd>{when(d.ownership_verified_at)}</dd>
        <dt>Routing proved</dt><dd>{when(d.routing_verified_at)}</dd>
        <dt>Certificate</dt><dd>{label(d.certificate_status ?? 'unknown')}{d.certificate_expires_at && <> until {when(d.certificate_expires_at)}</>} <small>({label(d.certificate_mode ?? 'managed')})</small></dd>
        {d.suspended_reason && (<><dt>Suspended because</dt><dd>{d.suspended_reason}</dd></>)}
        {d.failed_reason && (<><dt>Failed because</dt><dd>{d.failed_reason}</dd></>)}
      </dl>
      {d.dns_instructions != null && (
        <details open={pending}>
          <summary>DNS instructions</summary>
          <DnsInstructions steps={d.dns_instructions} />
        </details>
      )}
      {manage && (
        <div className="row">
          {pending && <Act id={d.id} action="verify" text="Check now" />}
          {d.status === 'failed' && <Act id={d.id} action="retry" text="Try again" />}
          {d.status === 'active' && !d.is_primary && <Act id={d.id} action="primary" text="Make primary" />}
          {d.status === 'suspended' && <Act id={d.id} action="reinstate" text="Reinstate" />}
          {d.status === 'active' && (
            <ActionForm action={domainAction} submit="Suspend" danger inline confirm="Suspend this domain? Visitors will no longer reach the hospital through it.">
              <input type="hidden" name="id" value={d.id} /><input type="hidden" name="action" value="suspend" />
              <Field name="reason" label="Reason" required />
            </ActionForm>
          )}
          {!d.is_primary && <Act id={d.id} action="remove" text="Remove" danger confirm="Remove this domain? Its name is held for a cooling-off period before anyone else can use it." />}
        </div>
      )}
    </article>
  );
}

function Act({ id, action, text, danger, confirm }: { id: string; action: string; text: string; danger?: boolean; confirm?: string }) {
  return (
    <ActionForm action={domainAction} submit={text} danger={danger} confirm={confirm} inline>
      <input type="hidden" name="id" value={id} /><input type="hidden" name="action" value={action} />
    </ActionForm>
  );
}

function PackageCard({ e }: { e: Entitlement }) {
  const v = e.values;
  return (
    <Card title="Your package" actions={e.status ? <Badge status={e.status} /> : undefined}>
      <dl className="kv">
        <dt>Package</dt><dd>{e.plan ? label(e.plan === 'starter' ? 'standard' : e.plan) : 'none: the most restricted allowances apply'}</dd>
        <dt>Custom domains</dt><dd>{e.usage.domains} of {v.max_domains ?? 'unlimited'}</dd>
        <dt>Deployment models</dt><dd>{v.deployment_models.map(label).join(', ')}</dd>
        <dt>Webhook delivery</dt><dd>{v.webhooks ? 'included' : 'not included'}</dd>
        <dt>Client certificates and signed assertions</dt><dd>{v.advanced_auth ? 'included' : 'not included'}</dd>
        <dt>Branding</dt><dd>{v.branding === 'full' ? 'name, logo and colours' : 'name and logo'}</dd>
      </dl>
      {e.overridden.length > 0 && <p className="empty">Agreed for this hospital beyond the package: {e.overridden.map(label).join(', ')}.</p>}
      <p className="empty">Packages are changed by the platform operator.</p>
    </Card>
  );
}
