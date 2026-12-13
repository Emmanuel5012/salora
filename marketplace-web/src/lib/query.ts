// Search pages are plain links and GET forms, so they work without JavaScript and can be shared. These helpers read the address safely.

type Raw = Record<string, string | string[] | undefined>;

export function one(raw: Raw, key: string): string | undefined {
  const v = raw[key];
  const s = Array.isArray(v) ? v[0] : v;
  const t = s?.trim();
  return t ? t : undefined;
}

export function flag(raw: Raw, key: string): boolean {
  const v = one(raw, key);
  return v === '1' || v === 'true' || v === 'on';
}

export function pageNumber(raw: Raw): number {
  const n = Number.parseInt(one(raw, 'page') ?? '1', 10);
  return Number.isFinite(n) && n >= 1 && n <= 1000 ? n : 1;
}

/** Keeps only values the API will accept; anything else is dropped rather than sent. */
export function inList(value: string | undefined, allowed: readonly string[]): string | undefined {
  return value && allowed.includes(value) ? value : undefined;
}

/** A link to the same search with some parameters changed. */
export function withParams(base: string, current: Record<string, string | undefined | boolean>, changes: Record<string, string | undefined | boolean>): string {
  const merged = { ...current, ...changes };
  const sp = new URLSearchParams();
  for (const [k, v] of Object.entries(merged)) {
    if (v === undefined || v === false || v === '') continue;
    sp.set(k, v === true ? '1' : v);
  }
  const qs = sp.toString();
  return qs ? `${base}?${qs}` : base;
}
