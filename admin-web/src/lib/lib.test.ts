import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, buildUrl, call, segment } from './api';
import { age, label, tone, when } from './format';
import { failure } from './result';
import { pick } from './scopes';

afterEach(() => vi.unstubAllGlobals());

const failed = (p: Promise<unknown>) => p.then(() => { throw new Error('expected a failure'); }, (e: unknown) => e as ApiError);
const reply = (status: number, body: unknown) => vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));

describe('segment', () => {
  it('accepts ids and credential keys', () => {
    expect(segment('01HZX3K9T6V8Q2M4N5P7R9S0AB')).toBe('01HZX3K9T6V8Q2M4N5P7R9S0AB');
    expect(segment('key_abc-123')).toBe('key_abc-123');
  });
  it.each(['../auth/me', 'a/b', '', 'a b', '%2e%2e', 'x?y=1', 'a'.repeat(65), null, 5])('refuses %s', (v) => {
    expect(() => segment(v)).toThrow(ApiError);
  });
});

describe('buildUrl', () => {
  it('joins the base and drops empty filters', () => {
    expect(buildUrl('/platform/domains', { q: 'a b', status: undefined })).toBe('http://127.0.0.1:8000/api/v1/platform/domains?q=a+b');
  });
});

describe('call', () => {
  it('sends the bearer token and returns the body', async () => {
    const f = reply(200, { data: 1 });
    vi.stubGlobal('fetch', f);
    expect(await call('GET', 'auth/me', { token: 'tok' })).toEqual({ data: 1 });
    const init = (f.mock.calls[0] as unknown as [string, RequestInit])[1];
    expect((init.headers as Record<string, string>).Authorization).toBe('Bearer tok');
    expect(init.cache).toBe('no-store');
  });
  it('turns an API refusal into its message and field errors', async () => {
    vi.stubGlobal('fetch', reply(422, { error: { code: 'validation_failed', message: 'Check the form.', details: { hostname: ['Not a valid hostname.'] } } }));
    const e = await failed(call('POST', 'domains', { token: 't', body: {} }));
    expect(e).toBeInstanceOf(ApiError);
    expect(e.message).toBe('Check the form.');
    expect(e.fields).toEqual({ hostname: 'Not a valid hostname.' });
  });
  it('hides server faults behind a plain message', async () => {
    vi.stubGlobal('fetch', reply(500, { message: 'SQLSTATE[HY000] secret detail' }));
    const e = await failed(call('GET', 'x'));
    expect(e.message).not.toMatch(/SQLSTATE/);
    expect(e.code).toBe('unavailable');
  });
  it('reports an unreachable API', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('fetch failed'); }));
    const e = await failed(call('GET', 'x'));
    expect(e.status).toBe(0);
    expect(e.code).toBe('unavailable');
  });
  it('marks 401 and 403', async () => {
    vi.stubGlobal('fetch', reply(401, { message: 'Unauthenticated.' }));
    expect((await failed(call('GET', 'x'))).isUnauthorised).toBe(true);
    vi.stubGlobal('fetch', reply(403, { error: { code: 'forbidden', message: 'no' } }));
    expect((await failed(call('GET', 'x'))).isForbidden).toBe(true);
  });
});

describe('failure', () => {
  it('uses a fixed message for permission refusals and unknown errors', () => {
    expect(failure(new ApiError(403, 'forbidden', 'raw')).message).toBe('You do not have permission to do that.');
    expect(failure(new Error('boom')).message).toBe('Something went wrong. Nothing was changed.');
  });
});

describe('format', () => {
  it('describes ages and missing times', () => {
    const now = Date.parse('2026-12-14T12:00:00Z');
    expect(age(null, now)).toBe('never');
    expect(age('2026-12-14T11:59:40Z', now)).toBe('just now');
    expect(age('2026-12-14T11:45:00Z', now)).toBe('15 min ago');
    expect(age('2026-12-14T07:00:00Z', now)).toBe('5 h ago');
    expect(when(undefined)).toBe('never');
    expect(when('nonsense')).toBe('unknown');
  });
  it('labels and tones statuses', () => {
    expect(label('pending_review')).toBe('Pending review');
    expect(tone('offline')).toBe('bad');
    expect(tone('degraded')).toBe('warn');
    expect(tone('active')).toBe('good');
    expect(tone('something_new')).toBe('neutral');
  });
});

describe('pick', () => {
  it('only accepts known filter values', () => {
    expect(pick(['a', 'b'], 'a')).toBe('a');
    expect(pick(['a', 'b'], "a' or 1=1")).toBeUndefined();
    expect(pick(['a', 'b'], ['a'])).toBeUndefined();
  });
});
