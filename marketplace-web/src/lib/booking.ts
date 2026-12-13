import { normalizeNigerianMobile } from './phone';

export const WINDOWS = [
  { value: 'morning', label: 'Morning' },
  { value: 'afternoon', label: 'Afternoon' },
  { value: 'evening', label: 'Evening' },
  { value: 'any', label: 'Any time' },
] as const;

export interface BookingFields {
  name: string;
  phone: string;
  preferred_date: string;
  preferred_window: string;
  service_id: string;
  provider_id: string;
  note: string;
  consent: boolean;
  company: string;
}

export type FieldErrors = Partial<Record<keyof BookingFields, string>>;

/** YYYY-MM-DD in Nigerian time (the facility's day), offset by [days]. */
export function lagosDate(days = 0, now: Date = new Date()): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Lagos', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(now.getTime() + days * 86400000));
  return parts;
}

/** The same rules the API applies, so mistakes are explained before anything is sent. */
export function validateBooking(f: BookingFields, now: Date = new Date()): FieldErrors {
  const e: FieldErrors = {};
  if (f.name.trim().length < 2) e.name = 'Enter your name.';
  if (f.name.trim().length > 100) e.name = 'That name is too long.';
  if (normalizeNigerianMobile(f.phone) === null) e.phone = 'Enter a Nigerian mobile number, for example 0803 123 4567.';
  if (!/^\d{4}-\d{2}-\d{2}$/.test(f.preferred_date)) e.preferred_date = 'Choose a date.';
  else if (f.preferred_date < lagosDate(0, now)) e.preferred_date = 'Choose today or a later date.';
  else if (f.preferred_date > lagosDate(60, now)) e.preferred_date = 'Requests can be made up to 60 days ahead.';
  if (!WINDOWS.some((w) => w.value === f.preferred_window)) e.preferred_window = 'Choose a time of day.';
  if (f.note.length > 300) e.note = 'Keep the note to 300 characters.';
  if (!f.consent) e.consent = 'Please agree so the facility can contact you.';
  return e;
}
