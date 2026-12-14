import { invoiceAction, overrideEntitlements, setPlanPrice } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Card, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { label } from '@/lib/format';
import type { Plan, SubscriptionInvoice } from '@/lib/types';

export const metadata = { title: 'Packages' };

const MODELS = ['shared_saas', 'dedicated_cloud', 'on_premises'];
const money = (minor?: number) => (minor === undefined ? 'not set' : minor === 0 ? 'Free' : `₦${(minor / 100).toLocaleString('en-NG', { minimumFractionDigits: 2 })}`);

export default async function Page() {
  const v = await requireViewer();
  const loaded = await safely(async () => (await call<{ data: Plan[] }>('GET', 'platform/plans', { token: v.token })).data);
  const invoices = await safely(async () => (await call<{ data: SubscriptionInvoice[] }>('GET', 'platform/subscription-invoices', { token: v.token })).data);
  return (
    <>
      <h1>Packages</h1>
      <p className="lead">What each package allows. A hospital can be given more for one contract below; every change is recorded with its reason.</p>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No packages are set up.</Empty> : (
        <Card title="Packages">
          <table>
            <thead><tr><th>Package</th><th>Price</th><th>Facilities</th><th>People</th><th>Domains</th><th>Deployment models</th><th>Webhooks</th><th>Advanced sign-in</th><th>Branding</th></tr></thead>
            <tbody>
              {loaded.data.map((p) => (
                <tr key={p.code}>
                  <td>{p.name}<br /><small><code>{p.code}</code></small></td>
                  <td>{money(p.price_minor)}{p.billing_interval ? ` / ${p.billing_interval === 'yearly' ? 'year' : 'month'}` : ''}</td>
                  <td>{p.entitlements ? (p.entitlements.max_facilities ?? 'Unlimited') : 'not set'}</td>
                  <td>{p.entitlements ? (p.entitlements.max_users ?? 'Unlimited') : 'not set'}</td>
                  <td>{p.entitlements ? (p.entitlements.max_domains ?? 'Unlimited') : 'not set'}</td>
                  <td>{p.entitlements?.deployment_models.map(label).join(', ') ?? 'not set'}</td>
                  <td>{p.entitlements ? (p.entitlements.webhooks ? 'Yes' : 'No') : 'not set'}</td>
                  <td>{p.entitlements ? (p.entitlements.advanced_auth ? 'Yes' : 'No') : 'not set'}</td>
                  <td>{p.entitlements ? label(p.entitlements.branding) : 'not set'}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <p className="empty">A package with nothing set is treated as the most restricted. Re-run the seeder after an upgrade to write these values.</p>
        </Card>
      )}
      <Card title="Set a package price">
        <ActionForm action={setPlanPrice} submit="Save price">
          <label className="field"><span>Package</span><select name="code">{loaded.ok && loaded.data.map((p) => <option key={p.code} value={p.code}>{p.name}</option>)}</select></label>
          <Field name="price_naira" label="Price in naira" type="number" required />
          <label className="field"><span>Billing cycle</span><select name="billing_interval"><option value="">Keep as it is</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></label>
          <Field name="reason" label="Reason (kept in the audit log)" required />
        </ActionForm>
        <p className="empty">Invoices already issued keep the price they were issued at. Payment is recorded by hand below; nothing is collected online.</p>
      </Card>
      <Card title="Package invoices">
        {!invoices.ok ? <Problem error={invoices.error} /> : invoices.data.length === 0 ? <Empty>No package invoices yet.</Empty> : (
          <table>
            <thead><tr><th>Number</th><th>Organization</th><th>Period</th><th>Amount</th><th>Status</th><th><span className="sr">Action</span></th></tr></thead>
            <tbody>
              {invoices.data.map((i) => (
                <tr key={i.id}>
                  <td>{i.number}</td><td><code>{i.organization_id}</code></td><td>{i.period_start} to {i.period_end}</td><td>{money(i.amount_minor)}</td>
                  <td>{label(i.status)}{i.overdue ? ' (overdue)' : ''}{i.payment_reference ? <><br /><small>{i.payment_reference}</small></> : null}</td>
                  <td>{i.status === 'issued' && (
                    <ActionForm action={invoiceAction} submit="Record payment" inline>
                      <input type="hidden" name="id" value={i.id} /><input type="hidden" name="action" value="paid" />
                      <input name="reference" placeholder="Bank reference" required />
                    </ActionForm>
                  )}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Card>
      <Card title="Override for one hospital">
        <ActionForm action={overrideEntitlements} submit="Save overrides" confirm="Replace this hospital's overrides with exactly what is filled in? Leaving everything empty clears them.">
          <Field name="organization_id" label="Organization id" required />
          <Field name="max_domains" label="Custom domains allowed" type="number" hint="Leave empty to follow the package." />
          <Field name="max_facilities" label="Facilities allowed" type="number" hint="Leave empty to follow the package." />
          <Field name="max_users" label="People allowed" type="number" hint="Leave empty to follow the package." />
          <fieldset className="checks">
            <legend>Deployment models allowed (none ticked: follow the package)</legend>
            {MODELS.map((m) => <label key={m}><input type="checkbox" name="deployment_models" value={m} /> {label(m)}</label>)}
          </fieldset>
          <label className="checks"><input type="checkbox" name="webhooks" value="1" /> Allow webhook delivery</label>
          <label className="checks"><input type="checkbox" name="advanced_auth" value="1" /> Allow client certificates and signed assertions</label>
          <label className="field"><span>Branding</span><select name="branding"><option value="">Follow the package</option><option value="basic">Name and logo</option><option value="full">Name, logo and colours</option></select></label>
          <Field name="reason" label="Reason (kept in the audit log)" required />
        </ActionForm>
      </Card>
    </>
  );
}
