'use server';

import { redirect } from 'next/navigation';
import { ApiError, requestBooking } from '@/lib/api';
import { validateBooking, type BookingFields, type FieldErrors } from '@/lib/booking';
import { visitorIp } from '@/lib/server';

export interface BookingState {
  errors?: FieldErrors;
  message?: string;
  values?: Partial<BookingFields>;
}

const text = (fd: FormData, key: string) => (typeof fd.get(key) === 'string' ? (fd.get(key) as string) : '');

/** Reads the form, checks it the way the API will, sends it, and moves to the confirmation page. Never keeps the phone number anywhere. */
export async function sendBookingRequest(_prev: BookingState, fd: FormData): Promise<BookingState> {
  const slug = text(fd, 'slug');
  if (!/^[a-z0-9-]{1,80}$/.test(slug)) return { message: 'That facility could not be found.' };

  const values: BookingFields = {
    name: text(fd, 'name').trim(),
    phone: text(fd, 'phone').trim(),
    preferred_date: text(fd, 'preferred_date'),
    preferred_window: text(fd, 'preferred_window'),
    service_id: text(fd, 'service_id'),
    provider_id: text(fd, 'provider_id'),
    note: text(fd, 'note').trim(),
    consent: text(fd, 'consent') === 'on' || text(fd, 'consent') === '1',
    company: text(fd, 'company'),
  };
  const errors = validateBooking(values);
  if (Object.keys(errors).length > 0) return { errors, values };

  let reference: string;
  let facility: string;
  try {
    const receipt = await requestBooking(
      slug,
      {
        name: values.name,
        phone: values.phone,
        preferred_date: values.preferred_date,
        preferred_window: values.preferred_window,
        ...(values.service_id ? { service_id: values.service_id } : {}),
        ...(values.provider_id ? { provider_id: values.provider_id } : {}),
        ...(values.note ? { note: values.note } : {}),
        consent: true,
        company: values.company,
      },
      await visitorIp(),
    );
    reference = receipt.reference;
    facility = receipt.facility;
  } catch (e) {
    if (e instanceof ApiError) {
      const fieldErrors: FieldErrors = {};
      for (const [k, v] of Object.entries(e.fields)) {
        if (k in values) fieldErrors[k as keyof BookingFields] = v;
      }
      if (e.code === 'invalid_phone') fieldErrors.phone = e.message;
      if (Object.keys(fieldErrors).length > 0) return { errors: fieldErrors, values };
      return { message: e.message, values };
    }
    return { message: 'Something went wrong. Your request was not sent. Please try again.', values };
  }
  redirect(`/facilities/${slug}/book/sent?ref=${encodeURIComponent(reference)}&to=${encodeURIComponent(facility)}`);
}
