import type { ReactNode } from 'react';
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

/** Loads a page's data; an API failure becomes a message in place of the page, not a crash. */
export async function safely<T>(load: () => Promise<T>): Promise<{ ok: true; data: T } | { ok: false; error: unknown }> {
  try {
    return { ok: true, data: await load() };
  } catch (e) {
    if (e instanceof ApiError && e.isUnauthorised) throw e;
    return { ok: false, error: e };
  }
}

interface DnsStep { step?: string; type?: string; name?: string; value?: string; note?: string }

/** The records a hospital must publish. Anything that is not a list of records is shown as plain text rather than trusted. */
export function DnsInstructions({ steps }: { steps: unknown }) {
  if (!Array.isArray(steps)) return <p className="empty">No instructions are available.</p>;
  return (
    <table>
      <thead><tr><th>Step</th><th>Type</th><th>Name</th><th>Value</th><th>Why</th></tr></thead>
      <tbody>
        {(steps as DnsStep[]).map((r, i) => (
          <tr key={i}><td>{label(String(r.step ?? ''))}</td><td>{String(r.type ?? '')}</td><td><code>{String(r.name ?? '')}</code></td><td><code>{String(r.value ?? '')}</code></td><td>{String(r.note ?? '')}</td></tr>
        ))}
      </tbody>
    </table>
  );
}
