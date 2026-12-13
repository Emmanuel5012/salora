import { describe, expect, it } from 'vitest';
import { clientIp, isIpAddress } from './client-ip';
import { validateBooking, lagosDate, type BookingFields } from './booking';
import { AVAILABILITY, formatNaira, howLongAgo, openingHours, prettyPhone, telHref, turnaround, typeLabel } from './format';
import { normalizeNigerianMobile } from './phone';
import { flag, inList, one, pageNumber, withParams } from './query';

describe('phone numbers', () => {
  it('accepts the usual ways of writing a Nigerian mobile number', () => {
    for (const raw of ['08031234567', '0803 123 4567', '0803-123-4567', '+2348031234567', '+234 803 123 4567', '2348031234567', '(0803) 1234567']) {
      expect(normalizeNigerianMobile(raw), raw).toBe('08031234567');
    }
    expect(normalizeNigerianMobile('07011234567')).toBe('07011234567');
    expect(normalizeNigerianMobile('09051234567')).toBe('09051234567');
  });

  it('refuses anything else, the way the API does', () => {
    for (const raw of ['', '12345', '0803123456', '080312345678', '0603 123 4567', '+2447031234567', 'abc', '0803 123 456a', '08231234567', '+1 202 555 0100']) {
      expect(normalizeNigerianMobile(raw), raw).toBeNull();
    }
  });
});

describe('the visitor address passed to the API', () => {
  it('forwards nothing without a trusted proxy', () => {
    expect(clientIp('203.0.113.9', 0)).toBeUndefined();
    expect(clientIp(undefined, 1)).toBeUndefined();
    expect(clientIp('', 1)).toBeUndefined();
  });

  it('takes the entry our own proxy added, and ignores anything a visitor typed before it', () => {
    expect(clientIp('203.0.113.9', 1)).toBe('203.0.113.9');
    expect(clientIp('10.9.9.9, 203.0.113.9', 1)).toBe('203.0.113.9');
    expect(clientIp('1.2.3.4, 203.0.113.9, 10.0.0.2', 2)).toBe('203.0.113.9');
    expect(clientIp('203.0.113.9', 2)).toBeUndefined();                    // fewer entries than trusted proxies: not believable
  });

  it('refuses a value that is not an address', () => {
    expect(clientIp('not-an-ip', 1)).toBeUndefined();
    expect(clientIp('203.0.113.9; DROP TABLE', 1)).toBeUndefined();
    expect(clientIp('999.1.1.1', 1)).toBeUndefined();
    expect(isIpAddress('2001:db8::1')).toBe(true);
    expect(isIpAddress('203.0.113.9')).toBe(true);
    expect(isIpAddress('2001:db8::zz')).toBe(false);
  });
});

describe('booking form rules', () => {
  const now = new Date('2027-03-02T10:00:00Z');
  const ok: BookingFields = { name: 'Ada Okafor', phone: '0803 123 4567', preferred_date: '2027-03-05', preferred_window: 'morning', service_id: '', provider_id: '', note: '', consent: true, company: '' };

  it('passes a complete request', () => {
    expect(validateBooking(ok, now)).toEqual({});
  });

  it('explains each mistake on its own field', () => {
    expect(validateBooking({ ...ok, name: ' ' }, now).name).toBeDefined();
    expect(validateBooking({ ...ok, phone: '12345' }, now).phone).toContain('Nigerian mobile');
    expect(validateBooking({ ...ok, preferred_date: '' }, now).preferred_date).toBeDefined();
    expect(validateBooking({ ...ok, preferred_date: '2027-03-01' }, now).preferred_date).toContain('today or a later');
    expect(validateBooking({ ...ok, preferred_date: '2027-06-01' }, now).preferred_date).toContain('60 days');
    expect(validateBooking({ ...ok, preferred_window: 'night' }, now).preferred_window).toBeDefined();
    expect(validateBooking({ ...ok, note: 'x'.repeat(301) }, now).note).toBeDefined();
    expect(validateBooking({ ...ok, consent: false }, now).consent).toBeDefined();
  });

  it('counts today and the 60th day as allowed, using Nigerian time', () => {
    expect(validateBooking({ ...ok, preferred_date: lagosDate(0, now) }, now).preferred_date).toBeUndefined();
    expect(validateBooking({ ...ok, preferred_date: lagosDate(60, now) }, now).preferred_date).toBeUndefined();
    expect(validateBooking({ ...ok, preferred_date: lagosDate(61, now) }, now).preferred_date).toBeDefined();
    // 23:30 UTC on 1 March is already 2 March in Lagos (UTC+1).
    expect(lagosDate(0, new Date('2027-03-01T23:30:00Z'))).toBe('2027-03-02');
  });
});

describe('formatting', () => {
  it('shows naira without needless decimals', () => {
    expect(formatNaira(350000)).toBe('₦3,500');
    expect(formatNaira(1200000)).toBe('₦12,000');
    expect(formatNaira(250050)).toBe('₦2,500.50');
    expect(formatNaira(5)).toBe('₦0.05');
  });

  it('writes phone numbers the way people read them and builds tel links', () => {
    expect(prettyPhone('08030000001')).toBe('0803 000 0001');
    expect(prettyPhone(null)).toBe('');
    expect(prettyPhone('+23480300')).toBe('+23480300');
    expect(telHref('0803 000 0001')).toBe('tel:08030000001');
    expect(telHref('+234 803 000 0001')).toBe('tel:+2348030000001');
  });

  it('says how long ago something was reported', () => {
    const now = new Date('2027-03-02T12:00:00Z');
    expect(howLongAgo('2027-03-02T11:59:30Z', now)).toBe('just now');
    expect(howLongAgo('2027-03-02T11:15:00Z', now)).toBe('45 minutes ago');
    expect(howLongAgo('2027-03-02T10:00:00Z', now)).toBe('2 hours ago');
    expect(howLongAgo('2027-03-02T11:00:00Z', now)).toBe('1 hour ago');
    expect(howLongAgo('2027-02-27T12:00:00Z', now)).toBe('3 days ago');
    expect(howLongAgo('not a date', now)).toBe('at an unknown time');
  });

  it('orders opening hours Monday to Sunday and skips days with none', () => {
    expect(openingHours({ sun: 'Closed', mon: '08:00-17:00', wed: '09:00-12:00' }).map((h) => h.day)).toEqual(['Monday', 'Wednesday', 'Sunday']);
    expect(openingHours(null)).toEqual([]);
  });

  it('labels kinds, availability and turnaround; unknown values fall back to themselves', () => {
    expect(typeLabel('diagnostic')).toBe('Diagnostic centre');
    expect(typeLabel('mystery')).toBe('mystery');
    expect(AVAILABILITY.in_stock?.label).toBe('Reported in stock');
    expect(AVAILABILITY.out?.tone).toBe('bad');
    expect(turnaround(6)).toBe('Results in about 6 hours');
    expect(turnaround(1)).toBe('Results in about 1 hour');
    expect(turnaround(48)).toBe('Results in about 2 days');
    expect(turnaround(null)).toBeNull();
  });
});

describe('reading the address of a search page', () => {
  it('takes the first value, trimmed, and ignores empty ones', () => {
    expect(one({ q: ['a', 'b'] }, 'q')).toBe('a');
    expect(one({ q: '  hospital ' }, 'q')).toBe('hospital');
    expect(one({ q: '   ' }, 'q')).toBeUndefined();
    expect(one({}, 'q')).toBeUndefined();
  });

  it('reads checkboxes, page numbers and allowed lists safely', () => {
    expect(flag({ verified: '1' }, 'verified')).toBe(true);
    expect(flag({ verified: 'on' }, 'verified')).toBe(true);
    expect(flag({ verified: '0' }, 'verified')).toBe(false);
    expect(pageNumber({ page: '3' })).toBe(3);
    expect(pageNumber({ page: '-4' })).toBe(1);
    expect(pageNumber({ page: 'abc' })).toBe(1);
    expect(pageNumber({ page: '5000' })).toBe(1);
    expect(inList('Lagos', ['Lagos', 'Abia'])).toBe('Lagos');
    expect(inList('Narnia', ['Lagos', 'Abia'])).toBeUndefined();
  });

  it('builds the address of the same search with a change', () => {
    expect(withParams('/facilities', { q: 'x', state: 'Lagos', emergency: true }, { page: '2' })).toBe('/facilities?q=x&state=Lagos&emergency=1&page=2');
    expect(withParams('/facilities', { q: 'x', page: '2' }, { page: undefined })).toBe('/facilities?q=x');
    expect(withParams('/facilities', {}, {})).toBe('/facilities');
    expect(withParams('/facilities', { q: 'a b&c' }, {})).toBe('/facilities?q=a+b%26c');
  });
});
