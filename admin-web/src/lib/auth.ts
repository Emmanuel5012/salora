import { redirect } from 'next/navigation';
import { ApiError, call } from './api';
import { clearSession, getToken } from './session';
import type { Me, Membership } from './types';

export interface Viewer { token: string; me: Me; membership: Membership | null }

/** The signed-in person, or a redirect to the sign-in page. A token the API no longer accepts ends the session here. */
export async function requireViewer(): Promise<Viewer> {
  const token = await getToken();
  if (!token) redirect('/login');
  try {
    const me = (await call<{ data: Me }>('GET', 'auth/me', { token })).data;
    return { token, me, membership: activeMembership(me) };
  } catch (e) {
    if (e instanceof ApiError && e.isUnauthorised) {
      await clearSession();
      redirect('/login');
    }
    throw e;
  }
}

export function activeMembership(me: Me): Membership | null {
  return me.memberships.find((m) => m.status === 'active') ?? null;
}

/** Hides what a person cannot use. A convenience only: the API checks every call. */
export function can(v: { membership: Membership | null }, permission: string): boolean {
  return v.membership?.permissions.includes(permission) ?? false;
}

export function homePath(me: Me): string {
  return me.is_platform_staff ? '/platform/connections' : '/hospital/connection';
}
