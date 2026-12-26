// The site's own icons: one 24-unit grid, one stroke. Decorative by default, because the words next to them say the same thing.
const PATHS = {
  hospital: 'M4 21V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v15M2 21h20M9 21v-4h6v4M12 7v6M9 10h6',
  doctor: 'M6 3H4.5v5a4.5 4.5 0 0 0 9 0V3H12M9 12.500V16a5 5 0 0 0 10 0v-2M19 14a2 2 0 1 0 0-4 2 2 0 0 0 0 4',
  pill: 'm10.500 20.500 10-10a4.950 4.950 0 0 0-7-7l-10 10a4.950 4.950 0 0 0 7 7ZM8.500 8.500l7 7',
  flask: 'M9 3h6M10 3v6.500L4.700 18a2 2 0 0 0 1.700 3h11.200a2 2 0 0 0 1.700-3L14 9.500V3M7.500 14.500h9',
  scan: 'M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2M12 7v10M8.500 9.500h7M8.500 12.500h7',
  ambulance: 'M3 17V7a1 1 0 0 1 1-1h10v11M14 10h4l3 3.500V17h-2M9 17h6M5 17H3M7 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4M17 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4M8.500 8.500v4M6.500 10.500h4',
  home: 'm3 11 9-8 9 8M5 9.500V20a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9.500M12 17.500s-3.500-2-3.500-4.300A1.800 1.800 0 0 1 12 12.300a1.800 1.800 0 0 1 3.500.900c0 2.300-3.500 4.300-3.500 4.300Z',
  video: 'M4 6h10a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2ZM16 10.500l6-3.500v10l-6-3.500',
  clipboard: 'M9 4H7a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2M9 3h6v3H9ZM9 13l2 2 4-4',
  shield: 'M12 3l8 3v5.500c0 4.500-3.200 8-8 9.500-4.800-1.500-8-5-8-9.500V6ZM12 8.500v6M9 11.500h6',
  verified: 'M12 3l8 3v5.500c0 4.500-3.200 8-8 9.500-4.800-1.500-8-5-8-9.500V6ZM8.500 12l2.500 2.500 4.500-5',
  tooth: 'M12 5.500C10.500 4 8.800 3.500 7.500 3.500 5 3.500 3.500 5.500 3.500 8c0 3 1.500 4.500 2 7.500.400 2.700.600 5 2 5 1.800 0 1.500-5.500 4.500-5.500s2.700 5.500 4.500 5.500c1.400 0 1.600-2.300 2-5 .500-3 2-4.500 2-7.500 0-2.500-1.500-4.500-4-4.500-1.300 0-3 .500-4.500 2Z',
  search: 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14M20.500 20.500 16 16',
  pin: 'M12 21.500s7-6.200 7-11.500a7 7 0 1 0-14 0c0 5.300 7 11.500 7 11.500ZM12 12.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5',
  directions: 'm3 11 18-8-8 18-2.500-7.500Z',
  clock: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 7v5l3.500 2',
  phone: 'M5 4h3.500l2 5-2.500 1.500a11 11 0 0 0 5.500 5.500l1.500-2.500 5 2V19a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2Z',
  mail: 'M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1ZM3.500 7l8.500 6 8.500-6',
  globe: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M3 12h18M12 3c2.500 2.500 3.800 5.500 3.800 9s-1.300 6.500-3.800 9c-2.500-2.500-3.800-5.500-3.800-9S9.500 5.500 12 3',
  calendar: 'M5 5h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1ZM4 10h16M8 3v4M16 3v4M9 15l2 2 4-4',
  wallet: 'M4 6h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h11M16.500 13h.010',
  heart: 'M12 20.500s-8.500-5-8.500-11a4.700 4.700 0 0 1 8.500-2.800 4.700 4.700 0 0 1 8.500 2.800c0 6-8.500 11-8.500 11Z',
  user: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8M4.500 20.500c.700-3.800 3.700-5.500 7.500-5.500s6.800 1.700 7.500 5.500',
  file: 'M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8ZM14 3v5h5M9 13h6M9 17h4',
  link: 'M10 14a4 4 0 0 0 6 .400l3-3a4 4 0 0 0-5.700-5.700L12 7M14 10a4 4 0 0 0-6-.400l-3 3a4 4 0 0 0 5.700 5.700L12 17',
  menu: 'M4 7h16M4 12h16M4 17h16',
  close: 'M6 6l12 12M18 6 6 18',
  down: 'm6 9 6 6 6-6',
  right: 'M5 12h14M13 6l6 6-6 6',
  sliders: 'M4 7h9M17 7h3M4 17h3M11 17h9M15 9a2 2 0 1 0 0-4 2 2 0 0 0 0 4M9 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4',
  check: 'm5 12.500 4.500 4.500L19 7.500',
  info: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 11v5M12 8h.010',
  alert: 'M12 4 2.500 20h19ZM12 10v4.500M12 17.200h.010',
} as const;

export type IconName = keyof typeof PATHS;

/** For drawings that place an icon inside a larger picture. */
export const iconPath = (name: IconName): string => PATHS[name];

export function Icon({ name, className }: { name: IconName; className?: string }) {
  return (
    <svg className={className ? `icon ${className}` : 'icon'} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false">
      <path d={PATHS[name]} />
    </svg>
  );
}

/** The kinds of place, each with one icon and one tint used everywhere. */
const TYPE: Record<string, { icon: IconName; tint: string }> = {
  hospital: { icon: 'hospital', tint: '' },
  clinic: { icon: 'doctor', tint: 'teal' },
  pharmacy: { icon: 'pill', tint: 'violet' },
  laboratory: { icon: 'flask', tint: 'amber' },
  diagnostic: { icon: 'scan', tint: 'amber' },
  dental: { icon: 'tooth', tint: 'teal' },
};

export const typeIcon = (type: string): IconName => TYPE[type]?.icon ?? 'hospital';

/** Stands in for a logo or photo: listings do not carry one, and an invented picture would mislead. */
export function Mark({ name, type, big }: { name: string; type: string; big?: boolean }) {
  return (
    <span className={['mark', TYPE[type]?.tint, big && 'big'].filter(Boolean).join(' ')} aria-hidden="true">
      {initials(name)}
    </span>
  );
}

export function PersonMark({ name, big }: { name: string; big?: boolean }) {
  return (
    <span className={big ? 'mark teal round big' : 'mark teal round'} aria-hidden="true">
      {initials(name)}
    </span>
  );
}

export function initials(name: string): string {
  const words = name.split(/\s+/).filter((w) => /^[\p{L}\p{N}]/u.test(w));
  return words.slice(0, 2).map((w) => [...w][0]!.toUpperCase()).join('');
}
