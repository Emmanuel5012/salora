import { describe, expect, it } from 'vitest';
import { navFor } from '@/components/nav';
import { can, homePath } from './auth';
import type { Me, Membership } from './types';

const membership = (permissions: string[]): Membership => ({ organization_id: 'o1', organization_name: 'Demo Hospital', status: 'active', roles: [], permissions });
const me = (over: Partial<Me> = {}): Me => ({ id: 'u', name: 'N', email: 'e@x.ng', is_platform_staff: false, platform_role: null, mfa_enabled: true, memberships: [], ...over });

describe('navigation', () => {
  it('shows a hospital administrator only what their permissions allow', () => {
    const all = navFor({ me: me(), membership: membership(['integrations.view', 'domains.view']) });
    expect(all.map((g) => g.heading)).toEqual(['Demo Hospital']);
    expect(all[0]!.items.map((i) => i.href)).toEqual(['/hospital/connection', '/hospital/deployment']);
    expect(navFor({ me: me(), membership: membership(['patients.view']) })).toEqual([]);
  });
  it('shows platform screens only to platform staff', () => {
    expect(navFor({ me: me(), membership: null })).toEqual([]);
    const g = navFor({ me: me({ is_platform_staff: true }), membership: null });
    expect(g.map((x) => x.heading)).toEqual(['Platform']);
    expect(g[0]!.items).toHaveLength(7);
  });
  it('sends people to the right first screen', () => {
    expect(homePath(me({ is_platform_staff: true }))).toBe('/platform/connections');
    expect(homePath(me())).toBe('/hospital/connection');
    expect(can({ membership: null }, 'x')).toBe(false);
  });
  it('gives reception the booking inbox, and only that', () => {
    const m = membership(['appointments.manage', 'patients.view']);
    expect(navFor({ me: me(), membership: m })[0]!.items.map((i) => i.href)).toEqual(['/hospital/bookings']);
    expect(homePath(me({ memberships: [m] }))).toBe('/hospital/bookings');
  });
});
