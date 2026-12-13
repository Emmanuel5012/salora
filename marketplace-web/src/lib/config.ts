// Settings come from the environment at the moment they are used, so tests and deployments can change them without a rebuild.
// Nothing here is ever sent to the browser.

export function apiBaseUrl(): string {
  const url = process.env.API_BASE_URL ?? (process.env.NODE_ENV === 'production' ? '' : 'http://127.0.0.1:8000/api/v1');
  if (!url) throw new Error('API_BASE_URL is not set. Set it to the address of the Salora API, for example https://api.example.ng/api/v1');
  return url.replace(/\/+$/, '');
}

export function siteUrl(): string {
  return (process.env.SITE_URL ?? 'http://localhost:3000').replace(/\/+$/, '');
}

export function operator(): { name: string; email: string } {
  return { name: (process.env.OPERATOR_NAME ?? '').trim(), email: (process.env.OPERATOR_CONTACT_EMAIL ?? '').trim() };
}

export function trustedProxyHops(): number {
  const n = Number.parseInt(process.env.TRUSTED_PROXY_HOPS ?? '0', 10);
  return Number.isFinite(n) && n > 0 && n <= 5 ? n : 0;
}
