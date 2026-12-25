'use client';

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { useEffect, useRef } from 'react';
import { Icon, type IconName } from './icon';

interface Item {
  href: string;
  label: string;
  icon: IconName;
}

const MAIN: Item[] = [
  { href: '/facilities', label: 'Hospitals and clinics', icon: 'hospital' },
  { href: '/doctors', label: 'Find doctors', icon: 'doctor' },
  { href: '/medicines', label: 'Medicines and pharmacies', icon: 'pill' },
  { href: '/services', label: 'Tests and diagnostics', icon: 'flask' },
];
const MORE: Item[] = [
  { href: '/care/ambulance', label: 'Ambulance services', icon: 'ambulance' },
  { href: '/care/home-care', label: 'Home healthcare', icon: 'home' },
  { href: '/care/telemedicine', label: 'Telemedicine', icon: 'video' },
  { href: '/care/packages', label: 'Health packages', icon: 'clipboard' },
  { href: '/insurance', label: 'Insurance providers', icon: 'shield' },
  { href: '/saved', label: 'Saved places', icon: 'heart' },
];

/**
 * One list for every screen size. On small screens it is a native popover shown as a drawer; on wide screens CSS lays the same list out in the
 * header. Opening, Escape and clicking outside are the browser's own, so the menu works before (and without) this script; the script marks the
 * current page and closes the menu after a page change.
 */
export function SiteNav() {
  const path = usePathname() ?? '';
  const menu = useRef<HTMLUListElement>(null);
  const more = useRef<HTMLUListElement>(null);
  const here = (href: string) => (path === href || path.startsWith(`${href}/`) ? ('page' as const) : undefined);

  useEffect(() => {
    const close = () => {
      for (const el of [more.current, menu.current]) if (el?.matches?.('[popover]') && isOpen(el)) el.hidePopover();
    };
    close();
    const wide = window.matchMedia?.('(min-width: 80rem)');
    wide?.addEventListener('change', close);
    return () => wide?.removeEventListener('change', close);
  }, [path]);

  const item = (n: Item) => (
    <li key={n.href}>
      <Link href={n.href} aria-current={here(n.href)}>
        <Icon name={n.icon} />
        {n.label}
      </Link>
    </li>
  );
  return (
    <nav className="site-nav" aria-label="Main">
      <button className="menu-button" type="button" popoverTarget="site-menu">
        <Icon name="menu" />
        Menu
      </button>
      <ul id="site-menu" className="menu" popover="auto" ref={menu}>
        <li className="menu-head">
          Menu
          <button className="icon-button" type="button" popoverTarget="site-menu" popoverTargetAction="hide" aria-label="Close the menu">
            <Icon name="close" />
          </button>
        </li>
        {MAIN.map(item)}
        <li className="group">
          <p className="group-title">More</p>
          <button className="group-button" type="button" popoverTarget="more-services">
            More
            <Icon name="down" />
          </button>
          <ul id="more-services" className="group-list" popover="auto" ref={more} aria-label="More">
            {MORE.map(item)}
          </ul>
        </li>
        <li className="divider">
          <p className="group-title">For you</p>
        </li>
        {item({ href: '/booking-status', label: 'Check a request', icon: 'calendar' })}
        <li>
          <Link href="/account" className="account-link" prefetch={false} aria-current={here('/account')}>
            <Icon name="user" />
            My account
          </Link>
        </li>
      </ul>
    </nav>
  );
}

function isOpen(el: HTMLElement): boolean {
  try {
    return el.matches(':popover-open');
  } catch {
    return false;                         // a browser without popovers shows the list in the page: nothing to close
  }
}
