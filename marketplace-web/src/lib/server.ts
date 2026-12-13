import { headers } from 'next/headers';
import { clientIp } from './client-ip';
import { trustedProxyHops } from './config';

/** The visitor's address as far as it can be trusted (see client-ip.ts), for passing on to the API. */
export async function visitorIp(): Promise<string | undefined> {
  const h = await headers();
  return clientIp(h.get('x-forwarded-for'), trustedProxyHops());
}
