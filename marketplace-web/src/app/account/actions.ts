'use server';

import { revalidatePath } from 'next/cache';
import { redirect } from 'next/navigation';
import { ApiError } from '@/lib/api';
import { ID, passwordProblem, REFERENCE, validateRegistration, type FormState } from '@/lib/account';
import { safeNext } from '@/lib/next-path';
import * as api from '@/lib/patient-api';
import { normalizeNigerianMobile } from '@/lib/phone';
import { visitorIp } from '@/lib/server';
import { asPatient, clearSession, getToken, setSession } from '@/lib/session';

// Every action is a public entry point: it checks its own input and signs in from the cookie itself. The API is the authority on what is allowed.

const text = (fd: FormData, key: string) => (typeof fd.get(key) === 'string' ? (fd.get(key) as string) : '');

function problem(e: unknown, values?: Record<string, string>): FormState {
  if (!(e instanceof ApiError)) return { message: 'Something went wrong. Please try again.', values };
  return Object.keys(e.fields).length > 0 ? { errors: e.fields, values } : { message: e.message, values };
}

export async function registerAccount(_prev: FormState, fd: FormData): Promise<FormState> {
  const values = Object.fromEntries(['first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'sex', 'consent'].map((k) => [k, text(fd, k).trim()]));
  const password = text(fd, 'password');
  const errors = validateRegistration(values);
  const weak = passwordProblem(password);
  if (weak) errors.password = weak;
  if (Object.keys(errors).length > 0) return { errors, values };
  try {
    const s = await api.register({ first_name: values.first_name!, last_name: values.last_name!, email: values.email!, phone: values.phone!, date_of_birth: values.date_of_birth!, sex: values.sex!, password, consent: true }, await visitorIp());
    await setSession(s.token, s.expires_at);
  } catch (e) {
    if (e instanceof ApiError && e.code === 'email_taken') return { errors: { email: e.message }, values };
    if (e instanceof ApiError && e.code === 'invalid_phone') return { errors: { phone: e.message }, values };
    return problem(e, values);
  }
  redirect(safeNext(text(fd, 'next')));
}

export async function signInAccount(_prev: FormState, fd: FormData): Promise<FormState> {
  const values = { email: text(fd, 'email').trim() };
  const password = text(fd, 'password');
  if (!values.email || !password) return { errors: { ...(values.email ? {} : { email: 'Enter your email address.' }), ...(password ? {} : { password: 'Enter your password.' }) }, values };
  try {
    const s = await api.signIn(values.email, password, await visitorIp());
    await setSession(s.token, s.expires_at);
  } catch (e) {
    return problem(e, values);
  }
  redirect(safeNext(text(fd, 'next')));
}

export async function signOutAccount(): Promise<void> {
  const token = await getToken();
  if (token) await api.signOut({ token, clientIp: await visitorIp() }).catch(() => undefined);        // the cookie goes either way
  await clearSession();
  redirect('/');
}

export async function bookTime(_prev: FormState, fd: FormData): Promise<FormState> {
  const slug = text(fd, 'slug');
  if (!/^[a-z0-9-]{1,80}$/.test(slug)) return { message: 'That facility could not be found.' };
  const values = { slot_id: text(fd, 'slot_id'), service_id: text(fd, 'service_id'), note: text(fd, 'note').trim(), consent: text(fd, 'consent') };
  const errors: Record<string, string> = {};
  if (!ID.test(values.slot_id)) errors.slot_id = 'Choose a time.';
  if (!ID.test(values.service_id)) errors.service_id = 'Choose what the visit is for.';
  if (values.note.length > 300) errors.note = 'Keep the note to 300 characters.';
  if (values.consent !== 'on') errors.consent = 'Please agree so the hospital can receive your booking.';
  if (Object.keys(errors).length > 0) return { errors, values };
  let reference: string | null;
  try {
    reference = (await asPatient(`/facilities/${slug}/book-time`, (who) => api.book(who, slug, { slot_id: values.slot_id, service_id: values.service_id, ...(values.note ? { note: values.note } : {}), consent: true }))).reference;
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;                                                          // a redirect to sign in, or a real fault
    if (e.code === 'slot_unavailable') revalidatePath(`/facilities/${slug}/book-time`);              // show the times that are still free
    return problem(e, values);
  }
  redirect(`/account/bookings/${reference}`);
}

async function onBooking(fd: FormData, work: (reference: string) => Promise<void>): Promise<FormState> {
  const reference = text(fd, 'reference');
  if (!REFERENCE.test(reference)) return { message: 'That booking could not be found.' };
  try {
    await work(reference);
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return { message: e.message };
  }
  revalidatePath(`/account/bookings/${reference}`);
  return {};
}

export async function cancelMyBooking(_prev: FormState, fd: FormData): Promise<FormState> {
  return onBooking(fd, async (r) => void (await asPatient(`/account/bookings/${r}`, (who) => api.cancelBooking(who, r))));
}

export async function checkMyPayment(_prev: FormState, fd: FormData): Promise<FormState> {
  return onBooking(fd, async (r) => void (await asPatient(`/account/bookings/${r}`, (who) => api.checkPayment(who, r))));
}

export async function payForBooking(_prev: FormState, fd: FormData): Promise<FormState> {
  return onBooking(fd, async (r) => {
    const { checkout_url } = await asPatient(`/account/bookings/${r}`, (who) => api.startPayment(who, r));
    if (!checkout_url.startsWith('https://')) throw new ApiError(502, 'bad_response', 'The payment page could not be opened. Please try again later.');
    redirect(checkout_url);
  });
}

export interface CodeState extends FormState {
  code?: string;
  expires_at?: string;
}
export async function newConnectCode(_prev: CodeState, _fd: FormData): Promise<CodeState> {
  try {
    return await asPatient('/account/connect', (who) => api.connectCode(who));
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return { message: e.message };
  }
}

export async function saveMyPhone(_prev: FormState, fd: FormData): Promise<FormState> {
  const values = { phone: text(fd, 'phone').trim() };
  if (normalizeNigerianMobile(values.phone) === null) return { errors: { phone: 'Enter a Nigerian mobile number, for example 0803 123 4567.' }, values };
  try {
    await asPatient('/account/settings', (who) => api.changePhone(who, values.phone));
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return problem(e, values);
  }
  return { done: 'Your number was changed.', values };
}

export async function changeMyPassword(_prev: FormState, fd: FormData): Promise<FormState> {
  const [current, next] = [text(fd, 'current_password'), text(fd, 'password')];
  const weak = passwordProblem(next);
  const errors = { ...(current ? {} : { current_password: 'Enter your current password.' }), ...(weak ? { password: weak } : {}) };
  if (Object.keys(errors).length > 0) return { errors };
  try {
    await asPatient('/account/settings', (who) => api.changePassword(who, current, next));
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return e.code === 'wrong_password' ? { errors: { current_password: e.message } } : problem(e);
  }
  return { done: 'Your password was changed. Every other phone and browser was signed out.' };
}

export async function closeMyAccount(_prev: FormState, fd: FormData): Promise<FormState> {
  const password = text(fd, 'close_password');
  if (!password) return { errors: { close_password: 'Enter your password.' } };
  try {
    await asPatient('/account/settings', (who) => api.closeAccount(who, password));
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return e.code === 'wrong_password' ? { errors: { close_password: e.message } } : problem(e);
  }
  await clearSession();
  redirect('/account/sign-in?closed=1');
}
