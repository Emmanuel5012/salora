import { logout, switchOrganization } from '@/app/actions';
import { can, seesBookings, type Viewer } from '@/lib/auth';
import { Icon, type IconName } from './icon';
import { MenuLink, SideMenu } from './side-menu';

export interface NavItem { href: string; text: string; icon: IconName }

/** The links a person can use. Hiding is a convenience: the API refuses what they may not do. */
export function navFor(v: Pick<Viewer, 'me' | 'membership'>): { heading: string; items: NavItem[] }[] {
  const groups: { heading: string; items: NavItem[] }[] = [];
  if (v.membership) {
    const items: NavItem[] = [];
    if (can(v, 'integrations.view')) items.push({ href: '/hospital/connection', text: 'Platform connection', icon: 'link' });
    if (seesBookings(v)) items.push({ href: '/hospital/bookings', text: 'Bookings', icon: 'calendar' });
    if (can(v, 'refunds.approve')) items.push({ href: '/hospital/refunds', text: 'Booking refunds', icon: 'wallet' });
    if (can(v, 'marketplace.manage')) items.push({ href: '/hospital/online-booking', text: 'Online booking', icon: 'clock' });
    if (can(v, 'domains.view') || can(v, 'deployment.view')) items.push({ href: '/hospital/deployment', text: 'Deployment and domains', icon: 'globe' });
    if (items.length) groups.push({ heading: v.membership.organization_name ?? 'Your hospital', items });
  }
  if (v.me.is_platform_staff) {
    groups.push({
      heading: 'Platform',
      items: [
        { href: '/platform/organizations', text: 'Organizations', icon: 'hospital' },
        { href: '/platform/connections', text: 'Connections', icon: 'link' },
        { href: '/platform/profiles', text: 'Provider profiles', icon: 'profile' },
        { href: '/platform/listings', text: 'Marketplace listings', icon: 'listing' },
        { href: '/platform/domains', text: 'Domains', icon: 'globe' },
        { href: '/platform/deployments', text: 'Deployments', icon: 'server' },
        { href: '/platform/packages', text: 'Packages', icon: 'box' },
      ],
    });
  }
  return groups;
}

function Brand() {
  return (
    <p className="brand">
      <span className="mark"><Icon name="plus" /></span>
      <span>Salora <small>Administration</small></span>
    </p>
  );
}

export function Shell({ viewer, children }: { viewer: Viewer; children: React.ReactNode }) {
  const groups = navFor(viewer);
  return (
    <div className="shell">
      <a className="skip" href="#content">Skip to the content</a>
      {/* Small screens only: the menu is behind a button there. */}
      <header className="topbar">
        <Brand />
        <button className="btn quiet" type="button" popoverTarget="side-menu"><Icon name="menu" />Menu</button>
      </header>
      <SideMenu>
        <div className="side-head">
          <Brand />
          <button className="icon-button" type="button" popoverTarget="side-menu" popoverTargetAction="hide" aria-label="Close the menu"><Icon name="close" /></button>
        </div>
        <nav aria-label="Main">
          {groups.map((g) => (
            <div key={g.heading}>
              <p className="nav-heading">{g.heading}</p>
              <ul>
                {g.items.map((i) => (
                  <li key={i.href}>
                    <MenuLink {...i} />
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
      </SideMenu>
      <main id="content" tabIndex={-1}>{children}</main>
    </div>
  );
}
