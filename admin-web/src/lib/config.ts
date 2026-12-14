// Settings come from the environment when used. Nothing here is sent to the browser.

export function apiBaseUrl(): string {
  const url = process.env.API_BASE_URL ?? (process.env.NODE_ENV === 'production' ? '' : 'http://127.0.0.1:8000/api/v1');
  if (!url) throw new Error('API_BASE_URL is not set. Set it to the address of the Salora API, for example https://api.example.ng/api/v1');
  return url.replace(/\/+$/, '');
}

/** The cookie that holds the API token is marked Secure unless explicitly running over plain http on a developer machine. */
export function cookieSecure(): boolean {
  return process.env.NODE_ENV === 'production' && process.env.ADMIN_INSECURE_COOKIES !== '1';
}
