'use server';

import { ApiError, lookupBooking } from '@/lib/api';
import { normalizeNigerianMobile } from '@/lib/phone';
import { visitorIp } from '@/lib/server';
import type { BookingLookup } from '@/lib/types';

export interface LookupState {
  result?: BookingLookup;
  notFound?: boolean;
  errors?: { reference?: string; phone?: string };
  message?: string;
  values?: { reference: string };
}

const text = (fd: FormData, key: string) => (typeof fd.get(key) === 'string' ? (fd.get(key) as string) : '');

/** The phone number is sent in the body of a POST (never in an address) and is not kept anywhere on this site. */
export async function checkBookingStatus(_prev: LookupState, fd: FormData): Promise<LookupState> {
  const reference = text(fd, 'reference').trim().toUpperCase();
  const phone = text(fd, 'phone').trim();
  const errors: NonNullable<LookupState['errors']> = {};
  if (!/^BK-[A-Z0-9]{4,12}$/.test(reference)) errors.reference = 'Enter the reference you were given, for example BK-AB12CD34.';
  if (normalizeNigerianMobile(phone) === null) errors.phone = 'Enter the mobile number you gave when you asked, for example 0803 123 4567.';
  if (errors.reference || errors.phone) return { errors, values: { reference } };

  try {
    const found = await lookupBooking(reference, phone, await visitorIp());
    return found ? { result: found, values: { reference } } : { notFound: true, values: { reference } };
  } catch (e) {
    return { message: e instanceof ApiError ? e.message : 'Something went wrong. Please try again.', values: { reference } };
  }
}
