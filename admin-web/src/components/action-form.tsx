'use client';

import { type ReactNode, useActionState } from 'react';
import type { ActionResult } from '@/lib/result';

type Action = (prev: ActionResult | null, form: FormData) => Promise<ActionResult>;

/** One form, one server action. Shows the outcome beside the button, and a secret exactly once (it is not stored anywhere). */
export function ActionForm({ action, children, submit, danger, confirm, inline, disabled, disabledHint }: { action: Action; children?: ReactNode; submit: string; danger?: boolean; confirm?: string; inline?: boolean; disabled?: boolean; disabledHint?: string }) {
  const [state, formAction, pending] = useActionState(action, null);
  return (
    <form
      action={formAction}
      className={inline ? 'inline-form' : 'stack'}
      onSubmit={(e) => {
        if (confirm && !window.confirm(confirm)) e.preventDefault();
      }}
    >
      {children}
      <div className="row">
        <button type="submit" className={danger ? 'btn danger' : 'btn'} disabled={pending || disabled}>
          {pending ? 'Working…' : submit}
        </button>
        {disabled && disabledHint && <small>{disabledHint}</small>}
        {state && (
          <span role={state.ok ? 'status' : 'alert'} className={state.ok ? 'msg ok' : 'msg bad'}>
            {state.message}
          </span>
        )}
      </div>
      {state?.fields && Object.keys(state.fields).length > 0 && (
        <ul className="field-errors">
          {Object.entries(state.fields).map(([k, v]) => (
            <li key={k}>{v}</li>
          ))}
        </ul>
      )}
      {state?.secret && (
        <div className="secret" role="alert">
          <strong>{state.secret.label}</strong>
          <code>{state.secret.value}</code>
          <p>{state.secret.note ?? 'Shown once.'} Copy it now: it cannot be shown again.</p>
        </div>
      )}
    </form>
  );
}
