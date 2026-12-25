import { cookies } from 'next/headers';
import { redirect } from 'next/navigation';
import { ApiError } from './api';
import { cookieSecure } from './config';
import { signInHref } from './next-path';
import { visitorIp } from './server';

// The patient's API token lives in an httpOnly cookie, so no script in the browser can read it. Every call to the API is made from this server.
// SameSite is "lax", not "strict": the payment page sends people back here with an ordinary link, and they must still be signed in when they arrive.
const SESSION = 'salora_patient';

export async function getToken(): Promise<string | null> {
  return (await cookies()).get(SESSION)?.value ?? null;
}

export async function setSession(token: string, expiresAt: string): Promise<void> {
  (await cookies()).set(SESSION, token, { httpOnly: true, secure: cookieSecure(), sameSite: 'lax', path: '/', expires: new Date(expiresAt) });
}

export async function clearSession(): Promise<void> {
  (await cookies()).delete(SESSION);
}

export interface Caller {
  token: string;
  clientIp?: string;
}

/** Runs [work] as the signed-in patient. Someone who is not signed in, or whose session ended, is sent to sign in and comes back to [here]. */
export async function asPatient<T>(here: string, work: (who: Caller) => Promise<T>): Promise<T> {
  const token = await getToken();
  if (!token) redirect(signInHref(here));
  try {
    return await work({ token, clientIp: await visitorIp() });
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) redirect(signInHref(here));
    throw e;
  }
}
