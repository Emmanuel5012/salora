import { beforeEach, describe, expect, it, vi } from 'vitest';

const requestBooking = vi.fn();
const lookupBooking = vi.fn();
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), requestBooking: (...a: unknown[]) => requestBooking(...a), lookupBooking: (...a: unknown[]) => lookupBooking(...a) }));
vi.mock('@/lib/server', () => ({ visitorIp: async () => '203.0.113.9' }));
const redirect = vi.fn((to: string) => {
  throw new Error(`NEXT_REDIRECT:${to}`);
});
vi.mock('next/navigation', () => ({ redirect: (to: string) => redirect(to) }));

import { ApiError } from '@/lib/api';
import { lagosDate } from '@/lib/booking';
import { checkBookingStatus } from './booking-status/actions';
import { sendBookingRequest } from './facilities/[slug]/book/actions';

function form(values: Record<string, string>) {
  const fd = new FormData();
  for (const [k, v] of Object.entries(values)) fd.set(k, v);
  return fd;
}

const good = { slug: 'demo-main-hospital', name: 'Ada Okafor', phone: '0803 123 4567', preferred_date: lagosDate(3), preferred_window: 'morning', service_id: '', provider_id: '', note: '', consent: 'on', company: '' };

beforeEach(() => {
  requestBooking.mockReset();
  lookupBooking.mockReset();
  redirect.mockClear();
});

describe('sending a booking request', () => {
  it('checks the form first and sends nothing when it is wrong, keeping what was typed', async () => {
    const state = await sendBookingRequest({}, form({ ...good, phone: '123', consent: '' }));
    expect(state.errors).toMatchObject({ phone: expect.stringContaining('Nigerian mobile'), consent: expect.any(String) });
    expect(state.values?.name).toBe('Ada Okafor');
    expect(requestBooking).not.toHaveBeenCalled();
  });

  it('refuses an address that is not a facility slug', async () => {
    const state = await sendBookingRequest({}, form({ ...good, slug: '../../etc' }));
    expect(state.message).toMatch(/could not be found/);
    expect(requestBooking).not.toHaveBeenCalled();
  });

  it('sends the request with the visitor address, only what was filled in, and moves to the confirmation page', async () => {
    requestBooking.mockResolvedValue({ reference: 'BK-AB12CD34', status: 'new', facility: 'DEMO Main Hospital', message: 'Sent' });
    await expect(sendBookingRequest({}, form({ ...good, service_id: 's1', note: ' Please call after 2pm ' }))).rejects.toThrow('NEXT_REDIRECT:/facilities/demo-main-hospital/book/sent?ref=BK-AB12CD34&to=DEMO%20Main%20Hospital');
    const [slug, body, ip] = requestBooking.mock.calls[0]!;
    expect(slug).toBe('demo-main-hospital');
    expect(body).toEqual({ name: 'Ada Okafor', phone: '0803 123 4567', preferred_date: good.preferred_date, preferred_window: 'morning', service_id: 's1', note: 'Please call after 2pm', consent: true, company: '' });
    expect(body).not.toHaveProperty('provider_id');
    expect(ip).toBe('203.0.113.9');
  });

  it('passes the hidden field on, so the API can quietly drop a program\'s request', async () => {
    requestBooking.mockResolvedValue({ reference: 'BK-ZZZZZZZZ', status: 'new', facility: 'X', message: '' });
    await expect(sendBookingRequest({}, form({ ...good, company: 'Acme' }))).rejects.toThrow('NEXT_REDIRECT');
    expect(requestBooking.mock.calls[0]![1]).toHaveProperty('company', 'Acme');
  });

  it('shows the API\'s field messages on the fields and keeps the values', async () => {
    requestBooking.mockRejectedValue(new ApiError(422, 'validation_failed', 'invalid', { phone: 'Enter a Nigerian mobile number.' }));
    const state = await sendBookingRequest({}, form(good));
    expect(state.errors).toEqual({ phone: 'Enter a Nigerian mobile number.' });
    expect(state.values?.phone).toBe('0803 123 4567');
    expect(redirect).not.toHaveBeenCalled();
  });

  it('explains a busy facility, a rate limit and a closed facility in words, and an outage without detail', async () => {
    for (const [e, expected] of [
      [new ApiError(429, 'facility_busy', 'This facility cannot take more online requests today. Please call them.'), /cannot take more online requests/],
      [new ApiError(429, 'rate_limited', 'Too many requests from your connection. Please wait a few minutes and try again.'), /wait a few minutes/],
      [new ApiError(422, 'not_accepting', 'This facility is not taking online requests. Please call them.'), /not taking online requests/],
    ] as const) {
      requestBooking.mockRejectedValueOnce(e);
      expect((await sendBookingRequest({}, form(good))).message).toMatch(expected);
    }
    requestBooking.mockRejectedValueOnce(new Error('ECONNRESET 10.0.0.5'));
    const state = await sendBookingRequest({}, form(good));
    expect(state.message).toMatch(/was not sent/);
    expect(state.message).not.toMatch(/ECONNRESET|10\.0\.0\.5/);
  });
});

describe('checking a request', () => {
  it('rejects a badly written reference or number without calling the API', async () => {
    const state = await checkBookingStatus({}, form({ reference: 'nope', phone: '12' }));
    expect(state.errors?.reference).toBeDefined();
    expect(state.errors?.phone).toBeDefined();
    expect(lookupBooking).not.toHaveBeenCalled();
  });

  it('upper-cases the reference, sends it with the number, and returns what was found or that nothing matched', async () => {
    lookupBooking.mockResolvedValueOnce({ reference: 'BK-AB12CD34', status: 'new', preferred_date: '2027-03-02', confirmed_for: null, facility: 'X', message: null });
    const found = await checkBookingStatus({}, form({ reference: ' bk-ab12cd34 ', phone: '08031234567' }));
    expect(found.result?.status).toBe('new');
    expect(lookupBooking).toHaveBeenCalledWith('BK-AB12CD34', '08031234567', '203.0.113.9');
    lookupBooking.mockResolvedValueOnce(null);
    expect((await checkBookingStatus({}, form({ reference: 'BK-AB12CD34', phone: '08031234567' }))).notFound).toBe(true);
  });

  it('shows a rate limit message and never the raw error', async () => {
    lookupBooking.mockRejectedValueOnce(new ApiError(429, 'rate_limited', 'Too many requests from your connection. Please wait a few minutes and try again.'));
    expect((await checkBookingStatus({}, form({ reference: 'BK-AB12CD34', phone: '08031234567' }))).message).toMatch(/wait a few minutes/);
    lookupBooking.mockRejectedValueOnce(new Error('socket hang up'));
    expect((await checkBookingStatus({}, form({ reference: 'BK-AB12CD34', phone: '08031234567' }))).message).not.toMatch(/socket/);
  });
});
