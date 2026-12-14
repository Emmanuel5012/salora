import { apiBaseUrl } from './config';

/** A refusal or failure from the API, in words an administrator can act on. Never carries a stack trace or the server's raw output. */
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
  get isUnauthorised() { return this.status === 401; }
  get isForbidden() { return this.status === 403; }
  get isNotFound() { return this.status === 404; }
}

/** Ids that reach a URL come from forms the visitor can edit, so they are checked before they become part of a path. */
const SAFE_SEGMENT = /^[A-Za-z0-9_-]{1,64}$/;
export function segment(value: unknown): string {
  if (typeof value !== 'string' || !SAFE_SEGMENT.test(value)) throw new ApiError(422, 'invalid_id', 'That identifier is not valid.');
  return value;
}

interface Options {
  token?: string;
  body?: unknown;
  query?: Record<string, string | undefined>;
  timeoutMs?: number;
}

export function buildUrl(path: string, query?: Options['query']): string {
  const url = new URL(`${apiBaseUrl()}/${path.replace(/^\/+/, '')}`);
  for (const [k, v] of Object.entries(query ?? {})) if (v) url.searchParams.set(k, v);
  return url.toString();
}

/** The organization a person with several memberships picked in the switcher (none when they have one, or when this runs outside a request). */
async function chosenOrganization(): Promise<string | null> {
  try {
    const id = await (await import('./session')).getOrg();
    return id && SAFE_SEGMENT.test(id) ? id : null;
  } catch {
    return null;
  }
}

export async function call<T = unknown>(method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE', path: string, o: Options = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (o.token) {
    headers.Authorization = `Bearer ${o.token}`;
    const org = await chosenOrganization();
    if (org) headers['X-Organization'] = org;
  }
  if (o.body !== undefined) headers['Content-Type'] = 'application/json';

  let res: Response;
  try {
    res = await fetch(buildUrl(path, o.query), { method, headers, body: o.body === undefined ? undefined : JSON.stringify(o.body), cache: 'no-store', signal: AbortSignal.timeout(o.timeoutMs ?? 10000) });
  } catch {
    throw new ApiError(0, 'unavailable', 'The Salora API is not reachable right now. Try again in a moment.');
  }

  let json: unknown = null;
  try { json = await res.json(); } catch { if (res.ok) throw new ApiError(res.status, 'bad_response', 'The API sent an answer this portal could not read.'); }

  if (!res.ok) {
    const j = json as { error?: { code?: string; message?: string; details?: Record<string, unknown> }; message?: string; errors?: Record<string, unknown> } | null;
    const fields: Record<string, string> = {};
    for (const [k, v] of Object.entries(j?.error?.details ?? j?.errors ?? {})) if (Array.isArray(v) && typeof v[0] === 'string') fields[k] = v[0];
    if (res.status >= 500) throw new ApiError(res.status, 'unavailable', 'The Salora API reported a fault. Try again in a moment.');
    if (res.status === 429) throw new ApiError(429, 'rate_limited', 'Too many attempts. Wait a few minutes and try again.');
    throw new ApiError(res.status, j?.error?.code ?? 'error', j?.error?.message ?? j?.message ?? 'The request could not be completed.', fields);
  }
  return json as T;
}
