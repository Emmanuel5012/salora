import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, buildUrl, getFacility, lookupBooking, requestBooking, searchFacilities } from './api';

const ok = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

beforeEach(() => {
  process.env.API_BASE_URL = 'https://api.example.ng/api/v1/';
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

function stubFetch(handler: (url: string, init: RequestInit) => Response | Promise<Response>) {
  const calls: { url: string; init: RequestInit }[] = [];
  vi.stubGlobal('fetch', async (url: string, init: RequestInit) => {
    calls.push({ url, init });
    return handler(url, init);
  });
  return calls;
}

describe('building requests', () => {
  it('joins the base address once, drops empty filters and writes booleans as 1', () => {
    expect(buildUrl('public/facilities', { q: 'lab', state: '', emergency: true, verified: false, page: 2, city: undefined })).toBe('https://api.example.ng/api/v1/public/facilities?q=lab&emergency=1&page=2');
  });

  it('refuses to run in production without an API address', () => {
    delete process.env.API_BASE_URL;
    const env = process.env as Record<string, string | undefined>;
    const before = env.NODE_ENV;
    env.NODE_ENV = 'production';
    expect(() => buildUrl('x')).toThrow(/API_BASE_URL/);
    env.NODE_ENV = before;
  });
});

describe('talking to the API', () => {
  it('passes the visitor address on, and asks for JSON', async () => {
    const calls = stubFetch(() => ok({ data: [], meta: { total: 0, page: 1, per_page: 10 } }));
    await searchFacilities({ q: 'x' }, '203.0.113.9');
    const headers = calls[0]!.init.headers as Record<string, string>;
    expect(headers['X-Forwarded-For']).toBe('203.0.113.9');
    expect(headers.Accept).toBe('application/json');
    expect(calls[0]!.url).toContain('per_page=10');
    expect(calls[0]!.init.cache).toBe('no-store');
  });

  it('sends nothing about the visitor when there is no trusted address', async () => {
    const calls = stubFetch(() => ok({ data: [], meta: { total: 0, page: 1, per_page: 10 } }));
    await searchFacilities({}, undefined);
    expect((calls[0]!.init.headers as Record<string, string>)['X-Forwarded-For']).toBeUndefined();
  });

  it('turns a missing listing into null, and keeps other failures as errors', async () => {
    stubFetch(() => ok({ error: { code: 'not_found', message: 'No query results' } }, 404));
    expect(await getFacility('nope')).toBeNull();
    stubFetch(() => ok({ error: { code: 'x', message: 'boom' } }, 500));
    await expect(getFacility('x')).rejects.toMatchObject({ status: 500, code: 'unavailable' });
  });

  it('puts only the slug in the address, safely encoded', async () => {
    const calls = stubFetch(() => ok({ error: { code: 'not_found', message: '' } }, 404));
    await getFacility('a/b?c');
    expect(calls[0]!.url).toContain('/public/facilities/a%2Fb%3Fc');
  });

  it('reports an unreachable API in plain words', async () => {
    vi.stubGlobal('fetch', async () => {
      throw new TypeError('fetch failed');
    });
    const e = await searchFacilities({}).catch((x) => x);
    expect(e).toBeInstanceOf(ApiError);
    expect(e.isUnavailable).toBe(true);
    expect(e.message).toMatch(/not reachable/);
    expect(e.message).not.toMatch(/fetch failed/);
  });

  it('explains being rate limited without technical detail', async () => {
    stubFetch(() => new Response('Too Many Attempts.', { status: 429 }));
    const e = await searchFacilities({}).catch((x) => x);
    expect(e.isRateLimited).toBe(true);
    expect(e.message).toMatch(/wait a few minutes/);
  });

  it('answers that cannot be read are an error, not a crash', async () => {
    stubFetch(() => new Response('<html>oops</html>', { status: 200 }));
    await expect(searchFacilities({})).rejects.toMatchObject({ code: 'bad_response' });
  });

  it('keeps field messages from a validation refusal', async () => {
    stubFetch(() => ok({ error: { code: 'validation_failed', message: 'The given data was invalid.', details: { phone: ['Enter a Nigerian mobile number.'], name: ['Required'] } } }, 422));
    const e = await requestBooking('demo', { name: '', phone: '1', preferred_date: '2027-03-02', preferred_window: 'any', consent: true }).catch((x) => x);
    expect(e.fields).toEqual({ phone: 'Enter a Nigerian mobile number.', name: 'Required' });
  });

  it('sends the booking and the lookup as POST bodies, never in the address', async () => {
    const calls = stubFetch((url) => (url.endsWith('/lookup') ? ok({ data: { reference: 'BK-1', status: 'new', preferred_date: '2027-03-02', confirmed_for: null, facility: 'X', message: null } }) : ok({ data: { reference: 'BK-ABCD1234', status: 'new', facility: 'X', message: 'Sent' } }, 201)));
    await requestBooking('demo', { name: 'Ada', phone: '08031234567', preferred_date: '2027-03-02', preferred_window: 'any', consent: true }, '203.0.113.9');
    await lookupBooking('BK-ABCD1234', '08031234567');
    for (const c of calls) {
      expect(c.init.method).toBe('POST');
      expect(c.url).not.toContain('0803');
      expect(JSON.parse(c.init.body as string)).toHaveProperty('phone', '08031234567');
      expect(c.init.cache).toBe('no-store');
    }
  });

  it('a lookup with no match is null; a rate limit is still an error', async () => {
    stubFetch(() => ok({ error: { code: 'not_found', message: 'No request matches' } }, 404));
    expect(await lookupBooking('BK-1', '08031234567')).toBeNull();
    stubFetch(() => new Response('', { status: 429 }));
    await expect(lookupBooking('BK-1', '08031234567')).rejects.toMatchObject({ status: 429 });
  });
});
