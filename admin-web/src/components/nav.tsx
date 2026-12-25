import Link from 'next/link';
import { logout, switchOrganization } from '@/app/actions';
import { can, seesBookings, type Viewer } from '@/lib/auth';

export interface NavItem { href: string; text: string }

/** The links a person can use. Hiding is a convenience: the API refuses what they may not do. */
export function navFor(v: Pick<Viewer, 'me' | 'membership'>): { heading: string; items: NavItem[] }[] {
  const groups: { heading: string; items: NavItem[] }[] = [];
  if (v.membership) {
    const items: NavItem[] = [];
    if (can(v, 'integrations.view')) items.push({ href: '/hospital/connection', text: 'Platform connection' });
    if (seesBookings(v)) items.push({ href: '/hospital/bookings', text: 'Bookings' });
    if (can(v, 'refunds.approve')) items.push({ href: '/hospital/refunds', text: 'Booking refunds' });
    if (can(v, 'marketplace.manage')) items.push({ href: '/hospital/online-booking', text: 'Online booking' });
    if (can(v, 'domains.view') || can(v, 'deployment.view')) items.push({ href: '/hospital/deployment', text: 'Deployment and domains' });
    if (items.length) groups.push({ heading: v.membership.organization_name ?? 'Your hospital', items });
  }
  if (v.me.is_platform_staff) {
    groups.push({
      heading: 'Platform',
      items: [
        { href: '/platform/organizations', text: 'Organizations' },
        { href: '/platform/connections', text: 'Connections' },
        { href: '/platform/profiles', text: 'Provider profiles' },
        { href: '/platform/listings', text: 'Marketplace listings' },
        { href: '/platform/domains', text: 'Domains' },
        { href: '/platform/deployments', text: 'Deployments' },
        { href: '/platform/packages', text: 'Packages' },
      ],
    });
  }
  return groups;
}

export function Shell({ viewer, children }: { viewer: Viewer; children: React.ReactNode }) {
  const groups = navFor(viewer);
  return (
    <div className="shell">
      <a className="skip" href="#content">Skip to the content</a>
      <aside>
        <p className="brand">Salora administration</p>
        <nav aria-label="Main">
          {groups.map((g) => (
            <div key={g.heading}>
              <p className="nav-heading">{g.heading}</p>
              <ul>
                {g.items.map((i) => (
                  <li key={i.href}>
                    <Link href={i.href}>{i.text}</Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
          {groups.length === 0 && <p className="empty">Your account has no administration screens.</p>}
        </nav>
        {viewer.me.memberships.filter((m) => m.status === 'active').length > 1 && (
          <form action={switchOrganization} className="switcher" aria-label="Switch organization">
            <label htmlFor="org">Working in</label>
            <select id="org" name="organization_id" defaultValue={viewer.membership?.organization_id}>
              {viewer.me.memberships.filter((m) => m.status === 'active').map((m) => (
                <option key={m.organization_id} value={m.organization_id}>{m.organization_name ?? m.organization_id}</option>
              ))}
            </select>
            <button type="submit" className="btn quiet">Switch</button>
          </form>
        )}
        <div className="who">
          <span>{viewer.me.name}</span>
          <small>{viewer.me.email}</small>
          {!viewer.me.mfa_enabled && <small className="warn">Two-step sign-in is not on for this account.</small>}
          <form action={logout}>
            <button type="submit" className="btn quiet">Sign out</button>
          </form>
        </div>
      </aside>
      <main id="content" tabIndex={-1}>{children}</main>
    </div>
  );
}
