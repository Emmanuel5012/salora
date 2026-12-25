import { withParams } from './query';

/** What a visitor can look for. Each kind has its own page; "Anything" shows the first few of every kind together. */
export const KINDS = [
  { value: '', label: 'Anything' },
  { value: 'hospital', label: 'Hospitals' },
  { value: 'clinic', label: 'Clinics' },
  { value: 'doctors', label: 'Doctors' },
  { value: 'medicines', label: 'Medicines' },
  { value: 'pharmacy', label: 'Pharmacies' },
  { value: 'tests', label: 'Tests and services' },
  { value: 'laboratory', label: 'Laboratories' },
  { value: 'diagnostic', label: 'Diagnostic centres' },
  { value: 'dental', label: 'Dental clinics' },
] as const;

const PAGES: Record<string, string> = { doctors: '/doctors', medicines: '/medicines', tests: '/services' };

/** Where a search of one kind is shown, or null when it is a search of everything. */
export function kindHref(kind: string | undefined, q?: string, state?: string): string | null {
  if (!kind || !KINDS.some((k) => k.value === kind)) return null;
  return PAGES[kind] ? withParams(PAGES[kind], { q, state }, {}) : withParams('/facilities', { q, state, type: kind }, {});
}

export interface Suggestion {
  group: string;
  label: string;
  detail: string;
  href: string;
  icon: 'hospital' | 'doctor' | 'pill' | 'flask' | 'pin';
}

export interface RawSuggestions {
  facilities: { slug: string; name: string; facility_type: string; city: string; state: string; verified: boolean }[];
  doctors: { name: string; title: string | null; specialty: string | null; facility: string; slug: string }[];
  specialties: string[];
  services: { name: string; category: string }[];
  medicines: string[];
  locations: { city: string | null; state: string }[];
}

/** Turns what the API matched into lines a visitor can choose, each leading to the page that shows it. */
export function toSuggestions(raw: RawSuggestions, state: string | undefined, words: { type: (t: string) => string; category: (c: string) => string }): Suggestion[] {
  return [
    ...raw.facilities.map((f): Suggestion => ({ group: 'Hospitals, clinics and pharmacies', label: f.name, detail: `${words.type(f.facility_type)} · ${f.city}, ${f.state}`, href: `/facilities/${f.slug}`, icon: 'hospital' })),
    ...raw.specialties.map((s): Suggestion => ({ group: 'Doctors', label: s, detail: 'Doctors with this specialty', href: withParams('/doctors', { specialty: s, state }, {}), icon: 'doctor' })),
    ...raw.doctors.map((d): Suggestion => ({ group: 'Doctors', label: [d.title, d.name].filter(Boolean).join(' '), detail: [d.specialty, d.facility].filter(Boolean).join(' · '), href: withParams('/doctors', { q: d.name, state }, {}), icon: 'doctor' })),
    ...raw.services.map((s): Suggestion => ({ group: 'Tests and services', label: s.name, detail: words.category(s.category), href: withParams('/services', { q: s.name, state }, {}), icon: 'flask' })),
    ...raw.medicines.map((m): Suggestion => ({ group: 'Medicines', label: m, detail: 'See which pharmacies report it', href: withParams('/medicines', { q: m, state }, {}), icon: 'pill' })),
    ...raw.locations.map((l): Suggestion => ({ group: 'Places', label: l.city ? `${l.city}, ${l.state}` : l.state, detail: l.city ? 'City' : 'State', href: withParams('/facilities', { state: l.state, city: l.city ?? undefined }, {}), icon: 'pin' })),
  ];
}
