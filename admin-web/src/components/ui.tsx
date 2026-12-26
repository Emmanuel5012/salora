import Link from 'next/link';
import { redirect } from 'next/navigation';
import type { CSSProperties, ReactNode } from 'react';
import { ApiError } from '@/lib/api';
import { label, tone } from '@/lib/format';

export function Badge({ status }: { status: string }) {
  return <span className={`badge ${tone(status)}`}>{label(status)}</span>;
}

export function Card({ title, children, actions }: { title?: string; children: ReactNode; actions?: ReactNode }) {
  return (
    <section className="card">
      {(title || actions) && (
        <header className="card-head">
          {title && <h2>{title}</h2>}
          {actions}
        </header>
      )}
      {children}
    </section>
  );
}

export function Empty({ children }: { children: ReactNode }) {
  return <p className="empty">{children}</p>;
}

/** The states a list can be narrowed to, as one row of links. The one in use is marked, and always shown. */
export function Filters({ links }: { links: { href: string; text: string; here: boolean }[] }) {
  return (
    <nav aria-label="Filter by status" className="filters">
      {links.map((l) => <Link key={l.href} href={l.href} prefetch={false} aria-current={l.here ? 'page' : undefined}>{l.text}</Link>)}
    </nav>
  );
}

/**
 * A table with a name. On a wide page the rows can be scrolled sideways with their first column staying in view; when there is no room for that,
 * each row becomes a card in which every value carries its column's heading. The first cell of a row is a `<th scope="row">`.
 */
export function Table({ name, heads, children }: { name: string; heads: string[]; children: ReactNode }) {
  const labels = Object.fromEntries(heads.map((h, i) => [`--h${i + 1}`, JSON.stringify(h)])) as CSSProperties;
  return (
    <div className="table" role="region" aria-label={name} tabIndex={0}>
      <table style={labels}>
        <thead><tr>{heads.map((h) => <th key={h} scope="col">{h}</th>)}</tr></thead>
        <tbody>{children}</tbody>
      </table>
    </div>
  );
}

export function Field({ name, label: text, type = 'text', required, hint, placeholder, autoComplete }: { name: string; label: string; type?: string; required?: boolean; hint?: string; placeholder?: string; autoComplete?: string }) {
  return (
    <label className="field">
      <span>{text}</span>
      <input name={name} type={type} required={required} placeholder={placeholder} autoComplete={autoComplete} />
      {hint && <small>{hint}</small>}
    </label>
  );
}

/** What a page shows when the API refused it or could not be reached. Never a stack trace. */
export function Problem({ error }: { error: unknown }) {
  const e = error instanceof ApiError ? error : null;
  const text = e?.isForbidden ? 'You do not have permission to see this page.' : (e?.message ?? 'This page could not be loaded.');
  return (
    <div className="problem" role="alert">
      <strong>{e?.isForbidden ? 'Not allowed' : 'Could not load'}</strong>
      <p>{text}</p>
    </div>
  );
}

/** Loads a page's data; an API failure becomes a message in place of the page, not a crash. A sign-in that ended meanwhile leads to the sign-in page. */
export async function safely<T>(load: () => Promise<T>): Promise<{ ok: true; data: T } | { ok: false; error: unknown }> {
  try {
    return { ok: true, data: await load() };
  } catch (e) {
    if (e instanceof ApiError && e.isUnauthorised) redirect('/login');
    return { ok: false, error: e };
  }
}

interface DnsStep { step?: string; type?: string; name?: string; value?: string; note?: string }

/** The records a hospital must publish. Anything that is not a list of records is shown as plain text rather than trusted. */
export function DnsInstructions({ steps }: { steps: unknown }) {
  if (!Array.isArray(steps)) return <p className="empty">No instructions are available.</p>;
  return (
    <Table name="Records to publish" heads={['Step', 'Type', 'Name', 'Value', 'Why']}>
      {(steps as DnsStep[]).map((r, i) => (
          <tr key={i}><th scope="row">{label(String(r.step ?? ''))}</th><td>{String(r.type ?? '')}</td><td><code>{String(r.name ?? '')}</code></td><td><code>{String(r.value ?? '')}</code></td><td>{String(r.note ?? '')}</td></tr>
        ))}
    </Table>
  );
}
