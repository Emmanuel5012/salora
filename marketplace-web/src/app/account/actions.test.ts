import { beforeEach, describe, expect, it, vi } from 'vitest';

const jar = new Map<string, string>();
const set = vi.fn((name: string, value: string, _options: Record<string, unknown>) => void jar.set(name, value));
vi.mock('next/headers', () => ({
  cookies: async () => ({ get: (n: string) => (jar.has(n) ? { value: jar.get(n) } : undefined), set, delete: (n: string) => jar.delete(n) }),
  headers: async () => new Headers(),
}));
vi.mock('next/cache', () => ({ revalidatePath: vi.fn() }));
vi.mock('next/navigation', () => ({
  redirect: (to: string) => {
    throw new Error(`NEXT_REDIRECT:${to}`);
  },
}));

import { bookTime, cancelMyBooking, changeMyPassword, closeMyAccount, newConnectCode, payForBooking, registerAccount, signInAccount, signOutAccount } from './actions';

const calls: { method: string; path: string; body: unknown; auth: string | null; cache: unknown }[] = [];
let answer: (path: string) => [number, unknown] = () => [200, { data: {} }];
const session = { data: { token: '7|secret-token', expires_at: '2027-01-08T10:00:00+00:00', account: {} } };

function form(values: Record<string, string>) {
  const fd = new FormData();
  for (const [k, v] of Object.entries(values)) fd.set(k, v);
  return fd;
}
const person = { first_name: 'Ada', last_name: 'Okafor', email: 'ada@example.test', phone: '0803 123 4567', date_of_birth: '1990-05-17', sex: 'female', password: 'long enough 1', consent: 'on' };
const slot = '01hzzzzzzzzzzzzzzzzzzzzzzz';

beforeEach(() => {
  jar.clear();
  set.mockClear();
  calls.length = 0;
  answer = () => [200, { data: {} }];
  vi.stubGlobal('fetch', async (url: string, init: RequestInit & { headers: Record<string, string> }) => {
    const path = new URL(url).pathname.replace('/api/v1/', '');
    calls.push({ method: init.method!, path, body: init.body ? JSON.parse(init.body as string) : undefined, auth: init.headers.Authorization ?? null, cache: init.cache });
    const [status, json] = answer(path);
    return new Response(JSON.stringify(json), { status });
  });
});

describe('making an account', () => {
  it('explains every mistake before sending anything, and never sends the password back to the page', async () => {
    const state = await registerAccount({}, form({ ...person, phone: '12', date_of_birth: '2020-01-01', password: 'short', consent: '' }));
    expect(Object.keys(state.errors!).sort()).toEqual(['consent', 'date_of_birth', 'password', 'phone']);
    expect(state.values?.first_name).toBe('Ada');
    expect(JSON.stringify(state)).not.toContain('short');
    expect(calls).toHaveLength(0);
  });

  it('keeps the token in a cookie no script can read, and goes back to where the person was', async () => {
    answer = () => [201, session];
    await expect(registerAccount({}, form({ ...person, next: '/facilities/demo/book-time?service=x' }))).rejects.toThrow('NEXT_REDIRECT:/facilities/demo/book-time?service=x');
    expect(calls[0]).toMatchObject({ path: 'patient/register', auth: null, cache: 'no-store', body: { first_name: 'Ada', device_name: 'Website', consent: true } });
    expect(set.mock.calls[0]![2]).toMatchObject({ httpOnly: true, sameSite: 'lax', path: '/' });
  });

  it('puts "already an account" on the email field', async () => {
    answer = () => [409, { error: { code: 'email_taken', message: 'There is already an account with that email. Sign in instead.' } }];
    expect((await registerAccount({}, form(person))).errors?.email).toMatch(/already an account/);
    expect(jar.size).toBe(0);
  });
});

describe('signing in and out', () => {
  it('shows a refusal and never follows an address of another site', async () => {
    answer = () => [401, { error: { code: 'invalid_credentials', message: 'The email or password is not right.' } }];
    expect((await signInAccount({}, form({ email: 'a@b.co', password: 'x' }))).message).toMatch(/not right/);
    answer = () => [200, session];
    for (const next of ['https://evil.example', '//evil.example', '/\\evil.example', '/account//evil.example', '/accountx', 'javascript:alert(1)']) {
      await expect(signInAccount({}, form({ email: 'a@b.co', password: 'x', next }))).rejects.toThrow(/^NEXT_REDIRECT:\/account$/);
    }
  });

  it('signs out even when the API cannot be reached', async () => {
    jar.set('salora_patient', 't');
    answer = () => {
      throw new Error('down');
    };
    await expect(signOutAccount()).rejects.toThrow('NEXT_REDIRECT:/');
    expect(jar.size).toBe(0);
  });
});

describe('booking and paying', () => {
  const good = { slug: 'demo-main-hospital', slot_id: slot, service_id: slot, note: '', consent: 'on' };

  it('sends people who are not signed in to sign in, without calling the API', async () => {
    await expect(bookTime({}, form(good))).rejects.toThrow('NEXT_REDIRECT:/account/sign-in?next=%2Ffacilities%2Fdemo-main-hospital%2Fbook-time');
    expect(calls).toHaveLength(0);
  });

  it('checks the choices, then books as the signed-in person and opens the booking', async () => {
    jar.set('salora_patient', 't');
    expect(Object.keys((await bookTime({}, form({ ...good, slot_id: '', consent: '' }))).errors!)).toEqual(['slot_id', 'consent']);
    answer = () => [201, { data: { reference: 'BK-AB12CD34' } }];
    await expect(bookTime({}, form(good))).rejects.toThrow('NEXT_REDIRECT:/account/bookings/BK-AB12CD34');
    expect(calls).toEqual([{ method: 'POST', path: 'patient/facilities/demo-main-hospital/bookings', auth: 'Bearer t', cache: 'no-store', body: { slot_id: slot, service_id: slot, consent: true } }]);
  });

  it('says when the time was just taken, and an ended session goes to sign in', async () => {
    jar.set('salora_patient', 't');
    answer = () => [409, { error: { code: 'slot_unavailable', message: 'That time has just been taken. Please pick another.' } }];
    expect((await bookTime({}, form(good))).message).toMatch(/just been taken/);
    answer = () => [401, { error: { code: 'unauthenticated', message: 'x' } }];
    await expect(cancelMyBooking({}, form({ reference: 'BK-AB12CD34' }))).rejects.toThrow('NEXT_REDIRECT:/account/sign-in?next=%2Faccount%2Fbookings%2FBK-AB12CD34');
  });

  it('opens the payment page only when it is a secure address, and refuses a made-up reference', async () => {
    jar.set('salora_patient', 't');
    answer = () => [200, { data: { checkout_url: 'https://checkout.example.test/abc' } }];
    await expect(payForBooking({}, form({ reference: 'BK-AB12CD34' }))).rejects.toThrow('NEXT_REDIRECT:https://checkout.example.test/abc');
    answer = () => [200, { data: { checkout_url: 'javascript:alert(1)' } }];
    expect((await payForBooking({}, form({ reference: 'BK-AB12CD34' }))).message).toMatch(/could not be opened/);
    calls.length = 0;
    expect((await payForBooking({}, form({ reference: '../me' }))).message).toMatch(/could not be found/);
    expect(calls).toHaveLength(0);
  });
});

describe('looking after the account', () => {
  beforeEach(() => jar.set('salora_patient', 't'));

  it('gives a connect code, and shows a refusal in words', async () => {
    answer = () => [200, { data: { code: 'ABCD-2345', expires_at: '2027-01-01T10:00:00+00:00' } }];
    expect((await newConnectCode({}, form({}))).code).toBe('ABCD-2345');
    answer = () => [429, {}];
    expect((await newConnectCode({}, form({}))).message).toMatch(/wait a few minutes/);
  });

  it('puts a wrong password on its field, and closing the account signs out', async () => {
    answer = () => [422, { error: { code: 'wrong_password', message: 'That is not your current password.' } }];
    expect((await changeMyPassword({}, form({ current_password: 'x', password: 'long enough 2' }))).errors?.current_password).toMatch(/not your current/);
    expect((await closeMyAccount({}, form({ close_password: 'x' }))).errors?.close_password).toMatch(/not your current/);
    expect(jar.size).toBe(1);
    answer = () => [200, { data: {} }];
    await expect(closeMyAccount({}, form({ close_password: 'x' }))).rejects.toThrow('NEXT_REDIRECT:/account/sign-in?closed=1');
    expect(jar.size).toBe(0);
  });
});
