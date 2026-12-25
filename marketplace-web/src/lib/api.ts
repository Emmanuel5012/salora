import { apiBaseUrl } from './config';
import type { RawSuggestions } from './search';
import type { BookingLookup, BookingReceipt, DoctorPage, FacilityCard, FacilityDetail, MedicineHit, Meta, Paged, ServiceHit } from './types';

/** A refusal or failure from the API, in words a visitor can act on. Never carries a stack trace or the server's raw output. */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly fields: Record<string, string> = {},
  ) {
    super(message);
    this.name = 'ApiError';
  }

  get isRateLimited() {
    return this.status === 429;
  }

  get isNotFound() {
    return this.status === 404;
  }

  get isUnavailable() {
    return this.status === 0 || this.status >= 500;
  }
}

interface Options {
  query?: Record<string, string | number | boolean | undefined | null>;
  body?: unknown;
  /** The visitor's address (already validated), so the API's per-address limits apply to them. */
  clientIp?: string;
  /** The signed-in patient's token. A call with a token is never cached. */
  token?: string;
  /** Seconds to cache a GET, or 0 for never. Pages that depend on a search never cache. */
  revalidate?: number;
  timeoutMs?: number;
}

const FRIENDLY: Record<string, string> = {
  rate_limited: 'Too many requests from your connection. Please wait a few minutes and try again.',
  unavailable: 'The service is not reachable right now. Please try again in a moment.',
  bad_response: 'The service sent an answer this website could not read. Please try again later.',
};

/** Builds the request. Exported for tests. */
export function buildUrl(path: string, query?: Options['query']): string {
  const url = new URL(`${apiBaseUrl()}/${path.replace(/^\/+/, '')}`);
  for (const [k, v] of Object.entries(query ?? {})) {
    if (v === undefined || v === null || v === '' || v === false) continue;
    url.searchParams.set(k, v === true ? '1' : String(v));
  }
  return url.toString();
}

export async function request<T>(method: 'GET' | 'POST' | 'PATCH', path: string, o: Options = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (o.body !== undefined) headers['Content-Type'] = 'application/json';
  if (o.clientIp) headers['X-Forwarded-For'] = o.clientIp;
  if (o.token) headers.Authorization = `Bearer ${o.token}`;

  let res: Response;
  try {
    res = await fetch(buildUrl(path, o.query), {
      method,
      headers,
      body: o.body === undefined ? undefined : JSON.stringify(o.body),
      signal: AbortSignal.timeout(o.timeoutMs ?? 8000),
      ...(method === 'GET' && o.revalidate && !o.token ? { next: { revalidate: o.revalidate } } : { cache: 'no-store' as const }),
    });
  } catch {
    throw new ApiError(0, 'unavailable', FRIENDLY.unavailable!);
  }

  let json: unknown = null;
  try {
    json = await res.json();
  } catch {
    if (res.ok) throw new ApiError(res.status, 'bad_response', FRIENDLY.bad_response!);
  }

  if (!res.ok) {
    const err = (json as { error?: { code?: string; message?: string; details?: Record<string, unknown> } } | null)?.error;
    const fields: Record<string, string> = {};
    for (const [k, v] of Object.entries(err?.details ?? {})) {
      if (Array.isArray(v) && typeof v[0] === 'string') fields[k] = v[0];
    }
    if (res.status === 429 && !err?.code) throw new ApiError(429, 'rate_limited', FRIENDLY.rate_limited!);
    if (res.status >= 500) throw new ApiError(res.status, 'unavailable', FRIENDLY.unavailable!);
    throw new ApiError(res.status, err?.code ?? 'error', err?.message ?? 'The request could not be completed.', fields);
  }
  return json as T;
}

// ---------------------------------------------------------------- the public endpoints

export interface FacilityFilters {
  q?: string;
  state?: string;
  city?: string;
  type?: string;
  service_category?: string;
  emergency?: boolean;
  verified?: boolean;
  /** Takes requests or offers set times on this website. */
  bookable?: boolean;
  insurer?: string;
  page?: number;
  per_page?: number;
}

export async function getMeta(): Promise<Meta> {
  return (await request<{ data: Meta }>('GET', 'public/meta', { revalidate: 3600 })).data;
}

export async function searchFacilities(f: FacilityFilters, clientIp?: string): Promise<Paged<FacilityCard>> {
  return request<Paged<FacilityCard>>('GET', 'public/facilities', { query: { per_page: 10, ...f }, clientIp });
}

/** A few checked listings for the home page. The same for everyone, so it is kept for a few minutes. */
export async function featuredFacilities(): Promise<FacilityCard[]> {
  return (await request<Paged<FacilityCard>>('GET', 'public/facilities', { query: { verified: true, per_page: 3 }, revalidate: 300 })).data;
}

/** Insurers named by the listings, for the filter. Without them the filter is a plain text box. */
export async function getInsurers(): Promise<string[]> {
  try {
    return (await request<{ data: string[] }>('GET', 'public/insurers', { revalidate: 600 })).data;
  } catch {
    return [];
  }
}

export async function searchDoctors(f: { q?: string; specialty?: string; state?: string; verified?: boolean; page?: number; per_page?: number }, clientIp?: string): Promise<DoctorPage> {
  return request<DoctorPage>('GET', 'public/doctors', { query: { per_page: 10, ...f }, clientIp });
}

export async function suggest(q: string, state?: string, clientIp?: string): Promise<RawSuggestions> {
  return (await request<{ data: RawSuggestions }>('GET', 'public/suggest', { query: { q, state }, clientIp, timeoutMs: 3000 })).data;
}

export async function getFacility(slug: string): Promise<FacilityDetail | null> {
  try {
    return (await request<{ data: FacilityDetail }>('GET', `public/facilities/${encodeURIComponent(slug)}`, { revalidate: 120 })).data;
  } catch (e) {
    if (e instanceof ApiError && e.isNotFound) return null;
    throw e;
  }
}

export async function searchMedicines(f: { q: string; state?: string; in_stock?: boolean; page?: number; per_page?: number }, clientIp?: string): Promise<Paged<MedicineHit>> {
  return request<Paged<MedicineHit>>('GET', 'public/medicines', { query: { per_page: 10, ...f }, clientIp });
}

export async function searchServices(f: { q?: string; category?: string; state?: string; max_price_minor?: number; sort?: string; page?: number; per_page?: number }, clientIp?: string): Promise<Paged<ServiceHit>> {
  return request<Paged<ServiceHit>>('GET', 'public/services', { query: { per_page: 10, ...f }, clientIp });
}

export interface BookingInput {
  name: string;
  phone: string;
  preferred_date: string;
  preferred_window: string;
  provider_id?: string;
  service_id?: string;
  note?: string;
  consent: boolean;
  company?: string;
}

export async function requestBooking(slug: string, input: BookingInput, clientIp?: string): Promise<BookingReceipt> {
  return (await request<{ data: BookingReceipt }>('POST', `public/facilities/${encodeURIComponent(slug)}/booking-requests`, { body: input, clientIp })).data;
}

export async function lookupBooking(reference: string, phone: string, clientIp?: string): Promise<BookingLookup | null> {
  try {
    return (await request<{ data: BookingLookup }>('POST', 'public/booking-requests/lookup', { body: { reference, phone }, clientIp })).data;
  } catch (e) {
    if (e instanceof ApiError && e.isNotFound) return null;
    throw e;
  }
}
