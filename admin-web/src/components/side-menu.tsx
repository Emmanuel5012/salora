'use client';

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { type ReactNode, useEffect, useRef } from 'react';
import { Icon, type IconName } from './icon';

/** One entry of the menu. It says, to the eye and to a screen reader, when it is the page that is open. */
export function MenuLink({ href, text, icon }: { href: string; text: string; icon: IconName }) {
  const path = usePathname() ?? '';
  return (
    <Link href={href} aria-current={path === href || path.startsWith(`${href}/`) ? 'page' : undefined}>
      <Icon name={icon} />
      {text}
    </Link>
  );
}

/**
 * The menu: beside the page on a wide screen, a drawer on a small one. The drawer is a native popover, as on the marketplace, so opening it, Escape
 * and clicking outside work without this script. The script only closes it once another page is open, or the window has become wide.
 */
export function SideMenu({ children }: { children: ReactNode }) {
  const path = usePathname();
  const menu = useRef<HTMLElement>(null);
  useEffect(() => {
    const close = () => {
      if (isOpen(menu.current)) menu.current?.hidePopover();
    };
    close();
    const wide = window.matchMedia?.('(min-width: 64rem)');
    wide?.addEventListener('change', close);
    return () => wide?.removeEventListener('change', close);
  }, [path]);
  return (
    <aside id="side-menu" popover="auto" ref={menu} aria-label="Menu and account">
      {children}
    </aside>
  );
}

function isOpen(el: HTMLElement | null): boolean {
  try {
    return el?.matches(':popover-open') ?? false;
  } catch {
    return false;                         // a browser without popovers shows the menu in the page: nothing to close
  }
}
