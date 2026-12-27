import { lagosDate } from './booking';
import { normalizeNigerianMobile } from './phone';
import type { PaymentStatus, Slot } from './patient-types';

export interface FormState {
  message?: string;
  done?: string;
  errors?: Record<string, string>;
  values?: Record<string, string>;
}

export const REFERENCE = /^BK-[A-Z0-9]{4,12}$/;
export const ID = /^[0-9a-z]{26}$/i;

export function passwordProblem(p: string): string | null {
  return p.length >= 10 && p.length <= 255 && /\p{L}/u.test(p) && /\d/.test(p) ? null : 'Use at least 10 characters, with letters and at least one number.';
}

/** The same rules the API applies, so mistakes are explained before anything is sent. */
export function validateRegistration(v: Record<string, string>, now: Date = new Date()): Record<string, string> {
  const e: Record<string, string> = {};
  if (v.first_name!.length < 2 || v.first_name!.length > 60) e.first_name = 'Enter your first name.';
  if (v.last_name!.length < 2 || v.last_name!.length > 60) e.last_name = 'Enter your last name.';
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.email!)) e.email = 'Enter your email address, for example ada@example.com.';
  if (normalizeNigerianMobile(v.phone!) === null) e.phone = 'Enter a Nigerian mobile number, for example 0803 123 4567.';
  if (!/^\d{4}-\d{2}-\d{2}$/.test(v.date_of_birth!) || v.date_of_birth! <= '1900-01-01') e.date_of_birth = 'Enter your date of birth.';
  else if (v.date_of_birth! > latestBirthDate(now)) e.date_of_birth = 'You must be at least 18 to have your own account.';
  if (v.sex !== 'female' && v.sex !== 'male') e.sex = 'Choose one.';
  if (v.consent !== 'on') e.consent = 'Please agree so we can make your account.';
  return e;
}

/** The youngest date of birth allowed: 18 years ago today, in Nigeria. */
export function latestBirthDate(now: Date = new Date()): string {
  const [y, rest] = [lagosDate(0, now).slice(0, 4), lagosDate(0, now).slice(4)];
  return `${Number(y) - 18}${rest}`;
}

/** Open times grouped by day (the hospital's day, in Nigeria), in order. */
export function byDay(slots: Slot[]): Map<string, Slot[]> {
  const days = new Map<string, Slot[]>();
  for (const s of slots) {
    const day = lagosDate(0, new Date(s.starts_at));
    days.set(day, [...(days.get(day) ?? []), s]);
  }
  return days;
}

type Tone = 'good' | 'warn' | 'bad' | '';
const STATUS: Record<string, [string, Tone]> = {
  unpaid: ['Waiting for your payment', 'warn'],
  new: ['Waiting for the hospital to confirm', 'warn'],
  requested: ['Waiting for the hospital to confirm', 'warn'],
  confirmed: ['Confirmed', 'good'],
  checked_in: ['You have arrived', 'good'],
  in_progress: ['In progress', 'good'],
  completed: ['Completed', ''],
  declined: ['The hospital could not take this booking', 'bad'],
  cancelled: ['Cancelled', 'bad'],
  expired: ['Closed: not completed in time', 'bad'],
  no_show: ['Missed', 'bad'],
};
export function visitStatus(status: string): { label: string; tone: Tone } {
  const [label, tone] = STATUS[status] ?? [status.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()), ''];
  return { label, tone: tone as Tone };
}

const PRESCRIPTION: Record<string, [string, Tone]> = {
  issued: ['Written by your doctor', ''],
  verified: ['Checked by the pharmacy', ''],
  completed: ['Given out by the pharmacy', 'good'],
  rejected: ['Not accepted by the pharmacy: ask your doctor', 'warn'],
  expired: ['Out of date: ask your doctor for a new one', 'bad'],
  cancelled: ['Cancelled: do not use it', 'bad'],
};

/** What became of a prescription, in a patient's words. The patient app says the same. */
export function prescriptionStatus(status: string): { label: string; tone: Tone } {
  const [label, tone] = PRESCRIPTION[status] ?? [status.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()), ''];
  return { label, tone: tone as Tone };
}

export interface Step {
  label: string;
  state: 'done' | 'now' | 'todo' | 'stopped';
}

/** How far a booking has got, in the order a patient lives through it. A booking that will not go ahead says so instead of showing later steps. */
export function visitSteps(status: string, paysOnline: boolean): Step[] {
  if (['declined', 'cancelled', 'expired', 'no_show'].includes(status)) return [{ label: 'Booked', state: 'done' }, { label: status === 'no_show' ? 'Missed' : 'Not going ahead', state: 'stopped' }];
  const labels = ['Booked', ...(paysOnline ? ['Paid'] : []), 'Confirmed', 'Your visit'];
  const now = status === 'unpaid' ? 1 : ['new', 'requested'].includes(status) ? labels.length - 2 : status === 'completed' ? labels.length : labels.length - 1;
  return labels.map((label, n) => ({ label, state: n < now ? 'done' : n === now ? 'now' : 'todo' }));
}

/** The same for a request sent without an account, which the facility answers by phone. */
export function requestSteps(status: string): Step[] {
  if (['declined', 'cancelled', 'expired'].includes(status)) return [{ label: 'Sent', state: 'done' }, { label: 'Not going ahead', state: 'stopped' }];
  const answered = status === 'confirmed';
  return [{ label: 'Sent', state: 'done' }, { label: 'Facility answers', state: answered ? 'done' : 'now' }, { label: 'Your visit', state: answered ? 'now' : 'todo' }];
}

export const PAYMENT: Record<PaymentStatus, string> = {
  at_hospital: 'Pay at the hospital',
  unpaid: 'Not paid yet',
  paid: 'Paid',
  refund_due: 'The hospital owes you this money back. They return it to you themselves: call them if it does not arrive.',
  refunded: 'The hospital recorded that your money was returned.',
  checking: 'Your payment needs to be checked by a person. Please call the hospital with your reference. Do not pay again.',
};

/** Morning, afternoon or evening in Nigeria, to group a long list of times. */
export function partOfDay(iso: string): 'Morning' | 'Afternoon' | 'Evening' {
  const hour = Number(new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', timeZone: 'Africa/Lagos' }).slice(0, 2));
  return hour < 12 ? 'Morning' : hour < 17 ? 'Afternoon' : 'Evening';
}

export function formatTime(iso: string): string {
  return new Date(iso).toLocaleTimeString('en-NG', { hour: 'numeric', minute: '2-digit', timeZone: 'Africa/Lagos' });
}
