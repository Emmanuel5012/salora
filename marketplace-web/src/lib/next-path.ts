/** Where to go after signing in. Only pages of this site: anything else (another address, a protocol, a backslash trick) becomes the account page. */
export function safeNext(raw: unknown): string {
  if (typeof raw !== 'string' || raw.length > 300 || !/^\/(account|facilities)(\/|\?|$)/.test(raw) || /[\\\s]|\/\//.test(raw)) return '/account';
  return raw;
}

export const signInHref = (next: string) => `/account/sign-in?next=${encodeURIComponent(safeNext(next))}`;
export const registerHref = (next: string) => `/account/register?next=${encodeURIComponent(safeNext(next))}`;
