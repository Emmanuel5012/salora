'use client';

import { usePathname } from 'next/navigation';
import { useEffect, useState, ViewTransition, type ReactNode } from 'react';

/**
 * Fades one page into the next when a link is followed. Only a change of address counts: a form that answers, or anything else that changes on
 * the same page, stays still. Browsers without view transitions just show the next page. A form that loads a whole new page fades through the
 * @view-transition rule in globals.css.
 */
export function PageMotion({ children }: { children: ReactNode }) {
  const path = usePathname();
  const [shown, setShown] = useState(path);
  useEffect(() => setShown(path), [path]);
  return (
    <ViewTransition update={path === shown ? 'none' : 'page'} default="none">
      {children}
    </ViewTransition>
  );
}
