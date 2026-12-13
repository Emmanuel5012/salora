/**
 * The visitor's address, to pass to the API so that its per-address rate limits apply to the visitor and not to this server.
 *
 * X-Forwarded-For is a list that each proxy appends to, so only the entries added by OUR proxies can be trusted: with `hops` proxies in
 * front of us, the visitor's address is the entry `hops` places from the end. Anything a visitor typed themselves sits earlier in the list
 * and is ignored. With no trusted proxy (hops = 0) nothing is forwarded.
 */
export function clientIp(forwardedFor: string | null | undefined, hops: number): string | undefined {
  if (!forwardedFor || hops < 1) return undefined;
  const list = forwardedFor.split(',').map((s) => s.trim()).filter(Boolean);
  const candidate = list[list.length - hops];
  return candidate && isIpAddress(candidate) ? candidate : undefined;
}

export function isIpAddress(value: string): boolean {
  const v4 = /^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)$/;
  const v6 = /^[0-9a-fA-F:]+$/;
  return v4.test(value) || (value.includes(':') && v6.test(value) && value.length <= 45);
}
