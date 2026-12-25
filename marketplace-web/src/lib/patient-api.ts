import { request } from './api';
import type { Account, Bill, LabResult, Prescription, Records, Slot, Visit } from './patient-types';
import type { Caller } from './session';

// The part of the API that belongs to a signed-in patient. Nothing here is ever cached.

export interface RegisterInput {
  first_name: string;
  last_name: string;
  email: string;
  phone: string;
  date_of_birth: string;
  sex: string;
  password: string;
  consent: true;
}
interface Session {
  token: string;
  expires_at: string;
  account: Account;
}

const DEVICE = { device_name: 'Website' };
const enc = encodeURIComponent;
const one = async <T>(p: Promise<{ data: T }>) => (await p).data;

export const register = (input: RegisterInput, clientIp?: string) => one<Session>(request('POST', 'patient/register', { body: { ...input, ...DEVICE }, clientIp }));
export const signIn = (email: string, password: string, clientIp?: string) => one<Session>(request('POST', 'patient/login', { body: { email, password, ...DEVICE }, clientIp }));
export const signOut = (who: Caller) => request<unknown>('POST', 'patient/logout', who);

export const me = (who: Caller) => one<Account>(request('GET', 'patient/me', who));
export const changePhone = (who: Caller, phone: string) => one<Account>(request('PATCH', 'patient/me', { ...who, body: { phone } }));
export const changePassword = (who: Caller, current_password: string, password: string) => request<unknown>('POST', 'patient/password', { ...who, body: { current_password, password } });
export const closeAccount = (who: Caller, password: string) => request<unknown>('POST', 'patient/close-account', { ...who, body: { password } });
export const connectCode = (who: Caller) => one<{ code: string; expires_at: string }>(request('POST', 'patient/connect-code', who));

export const slots = (who: Caller, slug: string) => one<Slot[]>(request('GET', `patient/facilities/${enc(slug)}/slots`, who));
export const book = (who: Caller, slug: string, body: { slot_id: string; service_id: string; note?: string; consent: true }) => one<Visit>(request('POST', `patient/facilities/${enc(slug)}/bookings`, { ...who, body }));
export const booking = (who: Caller, ref: string) => one<Visit>(request('GET', `patient/bookings/${enc(ref)}`, who));
export const cancelBooking = (who: Caller, ref: string) => one<Visit>(request('POST', `patient/bookings/${enc(ref)}/cancel`, who));
export const startPayment = (who: Caller, ref: string) => one<{ checkout_url: string }>(request('POST', `patient/bookings/${enc(ref)}/pay`, { ...who, timeoutMs: 20000 }));
export const checkPayment = (who: Caller, ref: string) => one<Visit>(request('POST', `patient/bookings/${enc(ref)}/check-payment`, { ...who, timeoutMs: 20000 }));

export const appointments = (who: Caller) => request<Records<Visit>>('GET', 'patient/appointments', who);
export const prescriptions = (who: Caller) => request<Records<Prescription>>('GET', 'patient/prescriptions', who);
export const bills = (who: Caller) => request<Records<Bill>>('GET', 'patient/bills', who);
export const labResults = (who: Caller) => request<Records<LabResult>>('GET', 'patient/lab-results', who);
