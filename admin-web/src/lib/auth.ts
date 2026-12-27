import { redirect } from 'next/navigation';
import { ApiError, call } from './api';
import { getOrg, getToken } from './session';
import type { Me, Membership } from './types';

export interface Viewer { token: string; me: Me; membership: Membership | null }

/**
 * The signed-in person, or a redirect to the sign-in page, also when the API no longer accepts the token.
 * The old cookie is left where it is: Next.js refuses to change cookies while a page is shown, the token opens nothing any more, and signing in replaces it.
 */
export async function requireViewer(): Promise<Viewer> {
  const token = await getToken();
  if (!token) redirect('/login');
  try {
    const me = (await call<{ data: Me }>('GET', 'auth/me', { token })).data;
    return { token, me, membership: activeMembership(me, await getOrg()) };
  } catch (e) {
    if (e instanceof ApiError && e.isUnauthorised) redirect('/login');
    throw e;
  }
}

export function activeMembership(me: Me, chosen?: string | null): Membership | null {
  const active = me.memberships.filter((m) => m.status === 'active');
  return active.find((m) => m.organization_id === chosen) ?? active[0] ?? null;
}

/** Hides what a person cannot use. A convenience only: the API checks every call. */
export function can(v: { membership: Membership | null }, permission: string): boolean {
  return v.membership?.permissions.includes(permission) ?? false;
}

/** The first screen a person can actually use: reception works in the booking inbox and cannot see the platform connection. */
export function homePath(me: Me): string {
  if (me.is_platform_staff) return '/platform/connections';
  const membership = activeMembership(me);
  return !can({ membership }, 'integrations.view') && seesBookings({ membership }) ? '/hospital/bookings' : '/hospital/connection';
}

export const seesBookings = (v: { membership: Membership | null }): boolean => can(v, 'marketplace.manage') || can(v, 'appointments.manage');
