/**
 * Nigerian mobile numbers, checked the way the API checks them (so a mistake is caught before the visitor submits).
 * Accepts 0803 123 4567, 08031234567, +234 803 123 4567 and 234 803 123 4567; returns the 11-digit local form, or null.
 */
export function normalizeNigerianMobile(raw: string): string | null {
  let d = raw.replace(/[\s\-()]+/g, '');
  if (d.startsWith('+234')) d = `0${d.slice(4)}`;
  else if (d.startsWith('234') && d.length === 13) d = `0${d.slice(3)}`;
  return /^0[789][01]\d{8}$/.test(d) ? d : null;
}
