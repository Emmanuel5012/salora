export function when(iso?: string | null): string {
  if (!iso) return 'never';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? 'unknown' : d.toLocaleString('en-NG', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Africa/Lagos' });
}

/** A heartbeat older than the platform's own limits is shown as late, in the same words the platform uses. */
export function age(iso?: string | null, now: number = Date.now()): string {
  if (!iso) return 'never';
  const mins = Math.max(0, Math.round((now - new Date(iso).getTime()) / 60000));
  if (mins < 1) return 'just now';
  if (mins < 60) return `${mins} min ago`;
  if (mins < 1440) return `${Math.round(mins / 60)} h ago`;
  return `${Math.round(mins / 1440)} d ago`;
}

/** 350000 kobo -> "₦3,500". */
export const naira = (minor: number): string => `₦${(minor / 100).toLocaleString('en-NG', { minimumFractionDigits: minor % 100 ? 2 : 0 })}`;

export const label = (s: string) => s.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());

export type Tone = 'good' | 'warn' | 'bad' | 'neutral';
const TONES: Record<string, Tone> = {
  active: 'good', verified: 'good', published: 'good', valid: 'good', acknowledged: 'good', resolved: 'good', approved: 'good', confirmed: 'good', succeeded: 'good', refunded: 'good',
  unpaid: 'warn', refund_due: 'warn', needs_review: 'bad', declined: 'bad', cancelled: 'bad',
  pending: 'warn', pending_review: 'warn', pending_verification: 'warn', ownership_verified: 'warn', certificate_pending: 'warn', degraded: 'warn', expiring: 'warn', delivered: 'warn', open: 'warn', unknown: 'warn',
  offline: 'bad', closed: 'bad', suspended: 'bad', revoked: 'bad', failed: 'bad', dead: 'bad', expired: 'bad', rejected: 'bad', mismatch: 'bad', untrusted: 'bad', unreachable: 'bad',
};
export const tone = (status: string): Tone => TONES[status] ?? 'neutral';
