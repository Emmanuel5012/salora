'use client';

import { Fragment, type ReactNode, useActionState, useId, useRef } from 'react';
import type { ActionResult } from '@/lib/result';

type Action = (prev: ActionResult | null, form: FormData) => Promise<ActionResult>;

/** One form, one server action. Shows the outcome beside the button, and a secret exactly once (it is not stored anywhere). */
export function ActionForm({ action, children, submit, danger, confirm, inline, disabled, disabledHint }: { action: Action; children?: ReactNode; submit: string; danger?: boolean; confirm?: string; inline?: boolean; disabled?: boolean; disabledHint?: string }) {
  const [state, formAction, pending] = useActionState(action, null);
  const form = useRef<HTMLFormElement>(null);
  const dialog = useRef<HTMLDialogElement>(null);
  const agreed = useRef(false);
  const id = useId();
  // "Suspend this domain? Visitors will no longer reach it." : the question is the heading, what follows is the explanation.
  const [, question, consequence] = /^(.*?\?)\s*(.*)$/s.exec(confirm ?? '') ?? [null, confirm ?? '', ''];
  return (
    <>
      <form
        ref={form}
        action={formAction}
        className={inline ? 'inline-form' : 'stack'}
        onSubmit={(e) => {
          if (!confirm || agreed.current) {
            agreed.current = false;
            return;
          }
          if (dialog.current?.showModal) {
            e.preventDefault();
            dialog.current.showModal();
          } else if (!window.confirm(confirm)) e.preventDefault();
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
        {state?.facts && (
          <dl className="kv">
            {state.facts.map((f) => <Fragment key={f.label}><dt>{f.label}</dt><dd>{f.value}</dd></Fragment>)}
          </dl>
        )}
      </form>
      {confirm && (
        // Escape and the browser's back gesture close it without doing anything. "Cancel" comes first, so it is what Enter presses.
        <dialog
          ref={dialog}
          className="ask"
          aria-labelledby={`${id}q`}
          aria-describedby={consequence ? `${id}c` : undefined}
          onClose={(e) => {
            const yes = e.currentTarget.returnValue === 'yes';
            e.currentTarget.returnValue = '';
            if (!yes) return;
            agreed.current = true;
            form.current?.requestSubmit();
            agreed.current = false;           // when the browser stopped it for a missing field, the next try asks again
          }}
        >
          <form method="dialog">
            <h1 id={`${id}q`}>{question}</h1>
            {consequence && <p id={`${id}c`}>{consequence}</p>}
            <div className="ask-buttons">
              <button value="" className="btn quiet">Cancel</button>
              <button value="yes" className={danger ? 'btn danger' : 'btn'}>{submit}</button>
            </div>
          </form>
        </dialog>
      )}
    </>
  );
}
