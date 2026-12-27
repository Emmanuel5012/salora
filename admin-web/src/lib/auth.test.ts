import { afterEach, describe, expect, it, vi } from 'vitest';

class Redirect extends Error { constructor(public to: string) { super(`redirect:${to}`); } }
const store = new Map<string, string>();
// What Next.js does while a page is being shown: its cookies can be read, and changing one is an error.
const refuse = () => { throw new Error('Cookies can only be modified in a Server Action or Route Handler.'); };

vi.mock('next/headers', () => ({ cookies: async () => ({ get: (k: string) => (store.has(k) ? { value: store.get(k) } : undefined), set: refuse, delete: refuse }) }));
vi.mock('next/navigation', () => ({ redirect: (to: string) => { throw new Redirect(to); } }));

import { safely } from '@/components/ui';
import { call } from './api';
import { requireViewer } from './auth';

const api = (status: number, body: unknown = {}) => vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })));
const thrown = (p: Promise<unknown>) => p.then(() => null, (e: unknown) => e as Error);

afterEach(() => { store.clear(); vi.unstubAllGlobals(); });

describe('opening a page', () => {
  it('goes to the sign-in page when nobody is signed in', async () => {
    expect(await thrown(requireViewer())).toMatchObject({ to: '/login' });
  });
  it('goes to the sign-in page, not the error page, when the sign-in has ended', async () => {
    store.set('salora_admin', 'ended');
    api(401);
    expect(await thrown(requireViewer())).toMatchObject({ to: '/login' });
  });
  it('goes to the sign-in page when the sign-in ends while the page loads its data', async () => {
    api(401);
    expect(await thrown(safely(() => call('GET', 'platform/organizations', { token: 'ended' })))).toMatchObject({ to: '/login' });
  });
  it('does not send a signed-in person away because the server has a problem', async () => {
    store.set('salora_admin', 'good');
    api(503);
    expect(await thrown(requireViewer())).toMatchObject({ name: 'ApiError', status: 503 });
    expect(await safely(() => call('GET', 'platform/organizations', { token: 'good' }))).toMatchObject({ ok: false, error: { status: 503 } });
  });
});
