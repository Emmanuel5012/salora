import { beforeEach, describe, expect, it, vi } from 'vitest';

const store = new Map<string, string>();
const revalidate = vi.fn();
class Redirect extends Error { constructor(public to: string) { super(`redirect:${to}`); } }

vi.mock('next/headers', () => ({
  cookies: async () => ({ get: (k: string) => (store.has(k) ? { value: store.get(k) } : undefined), set: (k: string, v: string) => store.set(k, v), delete: (k: string) => store.delete(k) }),
}));
vi.mock('next/cache', () => ({ revalidatePath: (p: string) => revalidate(p) }));
vi.mock('next/navigation', () => ({ redirect: (to: string) => { throw new Redirect(to); } }));

import * as actions from './actions';

const ME = { data: { id: 'u', name: 'A', email: 'a@x.ng', is_platform_staff: false, platform_role: null, mfa_enabled: false, memberships: [{ organization_id: 'o', organization_name: 'H', status: 'active', roles: [], permissions: ['integrations.manage'] }] } };
const ID = '01HZX3K9T6V8Q2M4N5P7R9S0AB';
const form = (o: Record<string, string>) => { const f = new FormData(); for (const [k, v] of Object.entries(o)) f.set(k, v); return f; };

interface Route { method: string; path: RegExp; status?: number; body: unknown }
function api(routes: Route[]) {
  const calls: { method: string; url: string; body: unknown; auth: string | null }[] = [];
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const u = new URL(url);
    calls.push({ method: init.method ?? 'GET', url: u.pathname.replace('/api/v1', ''), body: init.body ? JSON.parse(init.body as string) : undefined, auth: (init.headers as Record<string, string>).Authorization ?? null });
    const r = routes.find((x) => x.method === (init.method ?? 'GET') && x.path.test(u.pathname));
    if (!r) return new Response('{}', { status: 404 });
    return new Response(JSON.stringify(r.body), { status: r.status ?? 200, headers: { 'Content-Type': 'application/json' } });
  }));
  return calls;
}
const me: Route = { method: 'GET', path: /auth\/me$/, body: ME };
const rejects = async (p: Promise<unknown>) => (await p.then(() => null, (e) => e)) as Redirect | null;

beforeEach(() => { store.clear(); revalidate.mockReset(); vi.unstubAllGlobals(); });

describe('sign in', () => {
  it('keeps the token in a cookie and goes to the first screen', async () => {
    const calls = api([{ method: 'POST', path: /auth\/login$/, body: { data: { token: 'T1', expires_at: '2030-01-01T00:00:00Z', requires_mfa: false } } }, me]);
    const r = await rejects(actions.login(null, form({ email: 'a@x.ng', password: 'pw' })));
    expect(r?.to).toBe('/hospital/connection');
    expect(store.get('salora_admin')).toBe('T1');
    expect(calls[0]!.body).toMatchObject({ device_name: 'admin-portal' });
  });
  it('holds an MFA-pending token apart from the session', async () => {
    api([{ method: 'POST', path: /auth\/login$/, body: { data: { token: 'P1', requires_mfa: true } } }]);
    expect((await rejects(actions.login(null, form({ email: 'a@x.ng', password: 'pw' }))))?.to).toBe('/login/mfa');
    expect(store.has('salora_admin')).toBe(false);
    expect(store.get('salora_admin_mfa')).toBe('P1');
  });
  it('completes MFA and drops the pending token', async () => {
    store.set('salora_admin_mfa', 'P1');
    const calls = api([{ method: 'POST', path: /mfa\/verify$/, body: { data: { token: 'T2', requires_mfa: false } } }, me]);
    expect((await rejects(actions.verifyMfa(null, form({ code: '123456' }))))?.to).toBe('/hospital/connection');
    expect(store.get('salora_admin')).toBe('T2');
    expect(store.has('salora_admin_mfa')).toBe(false);
    expect(calls[0]!.auth).toBe('Bearer P1');
  });
  it('shows the API wording for a wrong password and sets no session', async () => {
    api([{ method: 'POST', path: /auth\/login$/, status: 401, body: { error: { code: 'invalid_credentials', message: 'The provided credentials are incorrect.' } } }]);
    const r = await actions.login(null, form({ email: 'a@x.ng', password: 'bad' }));
    expect(r).toMatchObject({ ok: false, message: 'The provided credentials are incorrect.' });
    expect(store.size).toBe(0);
  });
  it('signs out by revoking the token and clearing the cookie', async () => {
    store.set('salora_admin', 'T1');
    const calls = api([{ method: 'POST', path: /auth\/logout$/, body: {} }]);
    expect((await rejects(actions.logout()))?.to).toBe('/login');
    expect(calls[0]!.url).toBe('/auth/logout');
    expect(store.size).toBe(0);
  });
});

describe('changes', () => {
  beforeEach(() => store.set('salora_admin', 'T1'));

  it('shows a new secret once and refreshes the page', async () => {
    api([me, { method: 'POST', path: /credentials\/rotate$/, status: 201, body: { key_id: 'k2', client_secret: 'sek-123', note: 'Shown once.' } }]);
    const r = await actions.rotateCredential(null, form({ id: ID }));
    expect(r.ok).toBe(true);
    expect(r.secret).toEqual({ label: 'Client secret', value: 'sek-123', note: 'Shown once.' });
    expect(revalidate).toHaveBeenCalledWith('/hospital/connection');
  });
  it('refuses a tampered identifier without calling the API', async () => {
    const calls = api([me]);
    const r = await actions.rotateCredential(null, form({ id: '../../auth/logout' }));
    expect(r.ok).toBe(false);
    expect(calls.map((c) => c.url)).toEqual(['/auth/me']);
  });
  it('refuses an unknown domain action', async () => {
    const calls = api([me]);
    expect((await actions.domainAction(null, form({ id: ID, action: 'drop_everything' }))).ok).toBe(false);
    expect(calls.some((c) => c.method === 'POST')).toBe(false);
  });
  it('sends the reason when suspending and nothing else is changed on failure', async () => {
    const calls = api([me, { method: 'POST', path: /domains\/.+\/suspend$/, status: 422, body: { error: { code: 'validation_failed', message: 'Give a reason.', details: { reason: ['Too short.'] } } } }]);
    const r = await actions.domainAction(null, form({ id: ID, action: 'suspend', reason: 'x' }));
    expect(r).toMatchObject({ ok: false, message: 'Give a reason.', fields: { reason: 'Too short.' } });
    expect(calls.at(-1)!.body).toEqual({ reason: 'x' });
    expect(revalidate).not.toHaveBeenCalled();
  });
  it('shows a plain message when the API says no', async () => {
    api([me, { method: 'POST', path: /conflicts\/.+\/resolve$/, status: 403, body: { error: { code: 'forbidden', message: 'This action is unauthorized.' } } }]);
    expect(await actions.resolveConflict(null, form({ id: ID, note: 'done' }))).toEqual({ ok: false, message: 'You do not have permission to do that.', fields: undefined });
  });
  it('ends the session when the API stops accepting the token', async () => {
    api([me, { method: 'POST', path: /webhook\/secret$/, status: 401, body: { message: 'Unauthenticated.' } }]);
    expect((await rejects(actions.rotateWebhookSecret(null, form({ id: ID }))))?.to).toBe('/login');
    expect(store.has('salora_admin')).toBe(false);
  });
  it('sends platform scopes as a list and never the secret back to the page twice', async () => {
    const calls = api([me, { method: 'POST', path: /platform\/integrations\/connections$/, status: 201, body: { data: { client_id: 'c1' }, client_secret: 'S', note: 'once' } }]);
    const f = form({ organization_id: ID, transport: 'pull_connector' });
    f.append('scopes', 'events:read'); f.append('scopes', 'bookings:read');
    const r = await actions.createConnection(null, f);
    expect(calls.at(-1)!.body).toMatchObject({ scopes: ['events:read', 'bookings:read'], mtls_required: false });
    expect(r.secret?.value).toBe('S');
  });
  it('maps a profile decision to the API words', async () => {
    const calls = api([me, { method: 'POST', path: /provider-profiles\/.+\/review$/, body: { data: {} } }]);
    expect((await actions.reviewProfile(null, form({ id: ID, decision: 'approve', verified: '1' }))).ok).toBe(true);
    expect(calls.at(-1)!.body).toMatchObject({ decision: 'approve', verified: true });
    expect((await actions.reviewProfile(null, form({ id: ID, decision: 'delete' }))).ok).toBe(false);
  });
  it('sends only what was filled in as package overrides', async () => {
    const calls = api([me, { method: 'PUT', path: /organizations\/.+\/entitlements$/, body: { data: {} } }]);
    const f = form({ organization_id: ID, max_domains: '12', reason: 'Contract 17', advanced_auth: '1', branding: '' });
    f.append('deployment_models', 'on_premises');
    expect((await actions.overrideEntitlements(null, f)).ok).toBe(true);
    expect(calls.at(-1)!.body).toEqual({ overrides: { max_domains: 12, deployment_models: ['on_premises'], advanced_auth: true }, reason: 'Contract 17' });
    const cleared = await actions.overrideEntitlements(null, form({ organization_id: ID, reason: 'Contract ended' }));
    expect(cleared.message).toMatch(/cleared/);
    expect(calls.at(-1)!.body).toEqual({ overrides: {}, reason: 'Contract ended' });
  });
});

describe('booking inbox and organization switcher', () => {
  const two = { data: { ...ME.data, memberships: [{ organization_id: 'orgA', organization_name: 'A', status: 'active', roles: [], permissions: ['marketplace.manage'] }, { organization_id: 'orgB', organization_name: 'B', status: 'active', roles: [], permissions: [] }] } };

  it('only switches to an organization the person belongs to, and sends it with later calls', async () => {
    store.set('salora_admin', 'T1');
    const calls = api([{ method: 'GET', path: /auth\/me$/, body: two }]);
    expect((await rejects(actions.switchOrganization(form({ organization_id: 'orgZ' }))))?.to).toBe('/hospital/connection');
    expect(store.has('salora_admin_org')).toBe(false);
    await rejects(actions.switchOrganization(form({ organization_id: 'orgB' })));
    expect(store.get('salora_admin_org')).toBe('orgB');
    expect(calls.length).toBeGreaterThan(0);
  });

  it('confirms a request with an ISO time, and refuses a confirmation without one', async () => {
    store.set('salora_admin', 'T1');
    const calls = api([{ method: 'GET', path: /auth\/me$/, body: two }, { method: 'POST', path: /booking-requests\/[A-Za-z0-9]+\/decision$/, body: { data: {} } }]);
    const bad = await actions.decideBooking(null, form({ id: ID, decision: 'confirm' }));
    expect(bad.ok).toBe(false);
    const ok = await actions.decideBooking(null, form({ id: ID, decision: 'confirm', confirmed_for: '2030-05-01T09:30' }));
    expect(ok.ok).toBe(true);
    const sent = calls.find((c) => c.method === 'POST')!;
    expect(sent.url).toBe(`/marketplace/booking-requests/${ID}/decision`);
    expect((sent.body as { decision: string; confirmed_for: string }).decision).toBe('confirm');
    expect((sent.body as { confirmed_for: string }).confirmed_for).toMatch(/Z$/);
    expect((await actions.decideBooking(null, form({ id: ID, decision: 'delete' }))).ok).toBe(false);
    expect((await actions.decideBooking(null, form({ id: '../x', decision: 'decline' }))).ok).toBe(false);
  });
});

describe('organizations: load the demo data', () => {
  const answer = (over: object) => ({ data: { organization: { id: ID, name: 'DEMO Salora Teaching Hospital', demo_expires_at: '2030-01-04T09:00:00Z' }, created: false, added: [], not_loaded: [], accounts: [{ role: 'Doctor', email: 'demo.doctor@salora-demo.example.test' }], password: null, ...over } });
  const load = async (fields: Record<string, string>, route: Partial<Route>) => {
    store.set('salora_admin', 'T1');
    const calls = api([me, { method: 'POST', path: /platform\/demo\/load$/, ...route } as Route]);
    return { result: await actions.loadDemoAction(null, form(fields)), sent: calls.find((c) => c.method === 'POST')! };
  };

  it('says what a new demo hospital holds, who can sign in, and shows its password once', async () => {
    const { result, sent } = await load({ new_password: '1' }, { body: answer({ created: true, added: { patients: 13, visits: 1 }, password: 'Made0up0Pass0word0000' }) });
    expect(sent.body).toEqual({ new_password: true });
    expect(result.message).toContain('ready, with 13 patients, 1 visit.');
    expect(result.secret?.value).toBe('Made0up0Pass0word0000');
    expect(result.facts).toEqual([{ label: 'Doctor', value: 'demo.doctor@salora-demo.example.test' }]);
    expect(revalidate).toHaveBeenCalledWith('/platform/organizations');
  });

  it('keeps the password unless asked, and is plain about a day that was already loaded', async () => {
    const { result, sent } = await load({}, { body: answer({}) });
    expect(sent.body).toEqual({ new_password: false });
    expect(result).toMatchObject({ ok: true });
    expect(result.message).toContain('already there');
    expect(result.secret).toBeUndefined();
  });

  it('names a part that could not be loaded, and passes on a refusal', async () => {
    const part = await load({}, { body: answer({ added: { visits: 4 }, not_loaded: [{ part: 'Laboratory', reason: 'One or more tests do not exist or are inactive.' }] }) });
    expect(part.result.message).toContain('Added to the demo hospital: 4 visits. Not loaded: laboratory. One or more tests');
    const refused = await load({}, { status: 422, body: { error: { code: 'demo_not_created', message: 'This server has no demo hospital yet.' } } });
    expect(refused.result).toMatchObject({ ok: false, message: 'This server has no demo hospital yet.' });
  });
});

describe('organizations: suspend, reactivate and extend a demo', () => {
  const run = async (fields: Record<string, string>, routes: Route[]) => {
    store.set('salora_admin', 'T1');
    const calls = api([me, ...routes]);
    const result = await actions.organizationAction(null, form(fields));
    return { result, calls: calls.filter((c) => c.method !== 'GET') };
  };

  it('suspends through the status endpoint and refreshes the list', async () => {
    const { result, calls } = await run({ id: ID, action: 'suspend' }, [{ method: 'PATCH', path: /platform\/organizations\/[A-Za-z0-9]+\/status$/, body: { data: {} } }]);
    expect(result.ok).toBe(true);
    expect(calls[0]).toMatchObject({ method: 'PATCH', url: `/platform/organizations/${ID}/status`, body: { status: 'suspended' } });
    expect(revalidate).toHaveBeenCalledWith('/platform/organizations');
  });

  it('reactivates by setting the status to verified', async () => {
    const { result, calls } = await run({ id: ID, action: 'reactivate' }, [{ method: 'PATCH', path: /status$/, body: { data: {} } }]);
    expect(result.ok).toBe(true);
    expect(calls[0]!.body).toEqual({ status: 'verified' });
  });

  it('extends a demo through its own endpoint', async () => {
    const { result, calls } = await run({ id: ID, action: 'extend' }, [{ method: 'POST', path: /demo\/extend$/, body: { data: {} } }]);
    expect(result.ok).toBe(true);
    expect(calls[0]).toMatchObject({ method: 'POST', url: `/platform/organizations/${ID}/demo/extend` });
  });

  it('shows the API wording when a reactivation is refused, and rejects odd input', async () => {
    const refused = await run({ id: ID, action: 'reactivate' }, [{ method: 'PATCH', path: /status$/, status: 422, body: { error: { code: 'demo_expired', message: 'This demo has expired. Extend the demo to reactivate it.' } } }]);
    expect(refused.result.ok).toBe(false);
    expect((refused.result as { message: string }).message).toContain('expired');
    expect((await run({ id: ID, action: 'delete' }, [])).result.ok).toBe(false);
    expect((await run({ id: '../x', action: 'suspend' }, [])).result.ok).toBe(false);
  });
});

describe('bookings with a set time, and money', () => {
  beforeEach(() => store.set('salora_admin', 'T'));
  const ok = (method: string, path: RegExp): Route => ({ method, path, body: { data: {} } });

  it('confirms a set time without asking for one, but still needs a time for a plain request', async () => {
    const calls = api([me, ok('POST', /decision$/)]);
    expect(await actions.decideBooking(null, form({ id: ID, decision: 'confirm', set_time: '1' }))).toMatchObject({ ok: true });
    expect(calls.at(-1)!.body).toEqual({ decision: 'confirm' });
    const before = calls.length;
    expect(await actions.decideBooking(null, form({ id: ID, decision: 'confirm' }))).toMatchObject({ ok: false });
    expect(calls.slice(before).some((c) => c.url.endsWith('/decision'))).toBe(false);
  });
  it('attaches a patient by number, or registers a new one and says whether duplicates were ruled out', async () => {
    const calls = api([me, ok('POST', /\/patient$/)]);
    expect(await actions.attachBooking(null, form({ id: ID }))).toMatchObject({ ok: false });
    await actions.attachBooking(null, form({ id: ID, mrn: 'MRN-1' }));
    expect(calls.at(-1)!.body).toEqual({ mrn: 'MRN-1' });
    await actions.attachBooking(null, form({ id: ID, register_new: '1' }));
    expect(calls.at(-1)!.body).toEqual({ register_new: true, confirm_not_duplicate: false });
  });
  it('turns naira into kobo exactly and refuses nonsense', async () => {
    const calls = api([me, ok('PATCH', /services/)]);
    await actions.setOnlinePrice(null, form({ id: ID, service_id: ID, price_naira: '5,000.35' }));
    expect(calls.at(-1)!.body).toEqual({ online_price_minor: 500035 });
    await actions.setOnlinePrice(null, form({ id: ID, service_id: ID, price_naira: '' }));
    expect(calls.at(-1)!.body).toEqual({ online_price_minor: null });
    expect(await actions.setOnlinePrice(null, form({ id: ID, service_id: ID, price_naira: 'abc' }))).toMatchObject({ ok: false });
  });
  it('records a refund and sets or removes the hospital account', async () => {
    const calls = api([me, ok('POST', /booking-refunds/), ok('PUT', /settlement-account$/)]);
    await actions.recordBookingRefund(null, form({ id: ID, reference: 'RF-1' }));
    expect(calls.at(-1)).toMatchObject({ url: `/marketplace/booking-refunds/${ID}`, body: { reference: 'RF-1' } });
    await actions.setSettlementAccount(null, form({ id: ID, settlement_account: '' }));
    expect(calls.at(-1)!.body).toEqual({ settlement_account: null });
  });
});
