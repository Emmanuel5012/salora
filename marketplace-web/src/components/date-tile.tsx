/** A small calendar leaf. Decorative: the full date is always written in words beside it. */
export function DateTile({ iso }: { iso: string }) {
  const d = new Date(iso.length === 10 ? `${iso}T12:00:00Z` : iso);
  const part = (o: Intl.DateTimeFormatOptions) => d.toLocaleDateString('en-NG', { ...o, timeZone: 'Africa/Lagos' });
  return (
    <span className="date-tile" aria-hidden="true">
      <small>{part({ weekday: 'short' })}</small>
      <b>{part({ day: 'numeric' })}</b>
      <small>{part({ month: 'short' })}</small>
    </span>
  );
}
