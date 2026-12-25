'use client';

import { useSyncExternalStore } from 'react';

// Places a visitor saves stay in their own browser: nothing about them is sent to or kept by the website.

export interface SavedPlace {
  slug: string;
  name: string;
  type: string;
  city: string;
  state: string;
}

const KEY = 'salora_saved';
const LIMIT = 50;
const NONE: SavedPlace[] = [];
const listeners = new Set<() => void>();
let raw: string | null = null;
let current: SavedPlace[] = NONE;

function read(): SavedPlace[] {
  let next: string | null = null;
  try {
    next = window.localStorage.getItem(KEY);
  } catch {
    return current;                       // storage is switched off: saving lasts until the page closes
  }
  if (next !== raw) {
    raw = next;
    current = parse(next);
  }
  return current;
}

/** Exported for tests. Anything that is not a list of places is treated as nothing saved. */
export function parse(text: string | null): SavedPlace[] {
  try {
    const list: unknown = JSON.parse(text ?? '[]');
    if (!Array.isArray(list)) return NONE;
    return list.filter((p): p is SavedPlace => !!p && typeof p === 'object' && ['slug', 'name', 'type', 'city', 'state'].every((k) => typeof (p as Record<string, unknown>)[k] === 'string') && /^[a-z0-9-]{1,80}$/.test((p as SavedPlace).slug));
  } catch {
    return NONE;
  }
}

function write(list: SavedPlace[]) {
  current = list;
  raw = JSON.stringify(list);
  try {
    window.localStorage.setItem(KEY, raw);
  } catch {
    /* see read() */
  }
  listeners.forEach((l) => l());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  window.addEventListener('storage', listener);
  return () => {
    listeners.delete(listener);
    window.removeEventListener('storage', listener);
  };
}

/** null until the browser has been asked, so the page never flashes "nothing saved". */
export function useSaved(): SavedPlace[] | null {
  return useSyncExternalStore(subscribe, read, () => null as SavedPlace[] | null);
}

/** Returns true when the place is now saved. */
export function toggleSaved(p: SavedPlace): boolean {
  const list = read();
  const had = list.some((x) => x.slug === p.slug);
  write(had ? list.filter((x) => x.slug !== p.slug) : [p, ...list].slice(0, LIMIT));
  return !had;
}
