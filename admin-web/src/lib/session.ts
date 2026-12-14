import { cookies } from 'next/headers';
import { cookieSecure } from './config';

// The API token lives in an httpOnly cookie, so no script in the browser can read it. Every call to the API is made from this server.
const SESSION = 'salora_admin';
const PENDING = 'salora_admin_mfa';

const base = () => ({ httpOnly: true, secure: cookieSecure(), sameSite: 'strict' as const, path: '/' });

export async function getToken(): Promise<string | null> {
  return (await cookies()).get(SESSION)?.value ?? null;
}
export async function getPendingToken(): Promise<string | null> {
  return (await cookies()).get(PENDING)?.value ?? null;
}
export async function setSession(token: string, expiresAt?: string): Promise<void> {
  const c = await cookies();
  c.delete(PENDING);
  c.set(SESSION, token, { ...base(), ...(expiresAt ? { expires: new Date(expiresAt) } : {}) });
}
export async function setPending(token: string): Promise<void> {
  (await cookies()).set(PENDING, token, { ...base(), maxAge: 600 });
}
export async function clearSession(): Promise<void> {
  const c = await cookies();
  c.delete(SESSION);
  c.delete(PENDING);
}

// Which of their organizations a person with several is working in. A preference only: the API still checks membership on every call (X-Organization).
const ORG = 'salora_admin_org';
export async function getOrg(): Promise<string | null> {
  return (await cookies()).get(ORG)?.value ?? null;
}
export async function setOrg(id: string): Promise<void> {
  (await cookies()).set(ORG, id, { ...base(), maxAge: 60 * 60 * 24 * 30 });
}
