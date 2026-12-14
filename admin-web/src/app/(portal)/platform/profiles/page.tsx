import { reviewProfile } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Field, Problem, safely } from '@/components/ui';
import { call } from '@/lib/api';
import { requireViewer } from '@/lib/auth';
import { label, when } from '@/lib/format';
import { PROFILE_STATUSES, pick } from '@/lib/scopes';
import type { ProviderProfile } from '@/lib/types';

export const metadata = { title: 'Provider profiles' };

export default async function Page({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const v = await requireViewer();
  const status = pick(PROFILE_STATUSES, (await searchParams).status) ?? 'pending_review';
  const loaded = await safely(async () => (await call<{ data: ProviderProfile[] }>('GET', 'platform/provider-profiles', { token: v.token, query: { status } })).data);

  return (
    <>
      <h1>Provider profiles</h1>
      <p className="lead">What externally hosted hospitals ask to show on the marketplace. Nothing is public until it is approved here. A change to a name, address or type sends an approved profile back for review.</p>
      <nav aria-label="Filter by status" className="row">
        {PROFILE_STATUSES.map((s) => <a key={s} href={`/platform/profiles?status=${s}`} aria-current={status === s ? 'true' : undefined}>{label(s)}</a>)}
      </nav>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No profiles with status {label(status).toLowerCase()}.</Empty> : loaded.data.map((p) => (
        <Card key={p.id} title={p.display_name} actions={<Badge status={p.status} />}>
          <dl className="kv">
            <dt>Type</dt><dd>{p.facility_type ? label(p.facility_type) : 'not given'}</dd>
            <dt>Place</dt><dd>{[p.city, p.state].filter(Boolean).join(', ') || 'not given'}</dd>
            <dt>Version</dt><dd>{p.version}{p.verified && ', verified'}</dd>
            <dt>Published</dt><dd>{when(p.published_at)}</dd>
            {p.review_note && (<><dt>Last note</dt><dd>{p.review_note}</dd></>)}
          </dl>
          <ActionForm action={reviewProfile} submit="Approve" inline>
            <input type="hidden" name="id" value={p.id} /><input type="hidden" name="decision" value="approve" />
            <label className="checks"><input type="checkbox" name="verified" value="1" defaultChecked={p.verified} /> Mark as verified</label>
          </ActionForm>
          <div className="row">
            {(['reject', 'suspend'] as const).map((d) => (
              <ActionForm key={d} action={reviewProfile} submit={label(d)} danger inline>
                <input type="hidden" name="id" value={p.id} /><input type="hidden" name="decision" value={d} />
                <Field name="note" label="Note to the hospital" required />
              </ActionForm>
            ))}
          </div>
        </Card>
      ))}
    </>
  );
}
