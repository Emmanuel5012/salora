/** 350000 kobo -> "₦3,500". Whole naira are shown without decimals; anything else with two. */
export function formatNaira(minor: number): string {
  const naira = minor / 100;
  const whole = Number.isInteger(naira);
  return `₦${naira.toLocaleString('en-NG', { minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: 2 })}`;
}

const TYPE_LABELS: Record<string, string> = {
  hospital: 'Hospital',
  clinic: 'Clinic',
  pharmacy: 'Pharmacy',
  laboratory: 'Laboratory',
  diagnostic: 'Diagnostic centre',
  dental: 'Dental clinic',
  other: 'Health facility',
};

const CATEGORY_LABELS: Record<string, string> = {
  consultation: 'Consultation',
  diagnostics: 'Diagnostics',
  laboratory: 'Laboratory tests',
  imaging: 'Imaging and scans',
  pharmacy: 'Pharmacy',
  dental: 'Dental',
  maternity: 'Maternity',
  surgery: 'Surgery',
  emergency: 'Emergency',
  other: 'Other services',
};

export const typeLabel = (t: string) => TYPE_LABELS[t] ?? t;
export const categoryLabel = (c: string) => CATEGORY_LABELS[c] ?? c;

export const AVAILABILITY: Record<string, { label: string; tone: 'good' | 'warn' | 'bad' }> = {
  in_stock: { label: 'Reported in stock', tone: 'good' },
  low: { label: 'Reported low', tone: 'warn' },
  out: { label: 'Reported out of stock', tone: 'bad' },
};

const DAY_ORDER = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
const DAY_LABELS: Record<string, string> = { mon: 'Monday', tue: 'Tuesday', wed: 'Wednesday', thu: 'Thursday', fri: 'Friday', sat: 'Saturday', sun: 'Sunday' };

export function openingHours(hours: Record<string, string> | null): { key: string; day: string; hours: string }[] {
  if (!hours) return [];
  return DAY_ORDER.filter((d) => hours[d]).map((d) => ({ key: d, day: DAY_LABELS[d]!, hours: hours[d]! }));
}

/** What the listing says about today, in Nigeria: "08:00-17:00", "Emergency only", or null when it says nothing. */
export function hoursToday(hours: Record<string, string> | null | undefined, now: Date = new Date()): string | null {
  return hours?.[todayKey(now)] ?? null;
}

/** The three-letter day it is in Nigeria, whatever the server's own clock is set to. */
export function todayKey(now: Date = new Date()): string {
  return now.toLocaleDateString('en-GB', { weekday: 'short', timeZone: 'Africa/Lagos' }).slice(0, 3).toLowerCase();
}

/** "2 hours ago" for the time a pharmacy last reported its stock. The viewer's own clock is not trusted for anything but this wording. */
export function howLongAgo(iso: string, now: Date = new Date()): string {
  const t = new Date(iso).getTime();
  if (Number.isNaN(t)) return 'at an unknown time';
  const minutes = Math.max(0, Math.round((now.getTime() - t) / 60000));
  if (minutes < 2) return 'just now';
  if (minutes < 60) return `${minutes} minutes ago`;
  const hours = Math.round(minutes / 60);
  if (hours < 48) return `${hours} hour${hours === 1 ? '' : 's'} ago`;
  return `${Math.round(hours / 24)} days ago`;
}

/** 0803 000 0001 in the way people write it, from the 11 digits the API stores. */
export function prettyPhone(phone: string | null | undefined): string {
  if (!phone) return '';
  const d = phone.replace(/\D/g, '');
  return d.length === 11 ? `${d.slice(0, 4)} ${d.slice(4, 7)} ${d.slice(7)}` : phone;
}

/** For tel: links: keeps digits and a leading +. */
export function telHref(phone: string): string {
  return `tel:${phone.replace(/[^\d+]/g, '')}`;
}

export function formatDate(iso: string): string {
  const d = new Date(iso.length === 10 ? `${iso}T12:00:00` : iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString('en-NG', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Africa/Lagos' });
}

export function formatDateTime(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString('en-NG', { weekday: 'long', day: 'numeric', month: 'long', hour: 'numeric', minute: '2-digit', timeZone: 'Africa/Lagos' });
}

export function turnaround(hours: number | null): string | null {
  if (!hours) return null;
  if (hours < 24) return `Results in about ${hours} hour${hours === 1 ? '' : 's'}`;
  const days = Math.round(hours / 24);
  return `Results in about ${days} day${days === 1 ? '' : 's'}`;
}
