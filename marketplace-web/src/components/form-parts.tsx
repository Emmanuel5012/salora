'use client';

import { useEffect, useRef, useState, type ComponentProps, type ReactNode, type RefObject } from 'react';
import type { FormState } from '@/lib/account';

/** After an answer with mistakes, moves to the first wrong field (its message is read out with it), or to the general message when no field is to blame. */
export function useProblemFocus(state: FormState): RefObject<HTMLFormElement | null> {
  const form = useRef<HTMLFormElement>(null);
  useEffect(() => {
    if (state.message || state.errors) form.current?.querySelector<HTMLElement>('[aria-invalid="true"], [data-problem]')?.focus();
  }, [state]);
  return form;
}

export function FormMessage({ state }: { state: FormState }) {
  if (state.done)
    return (
      <p className="success" role="status">
        {state.done}
      </p>
    );
  return state.message ? (
    <p className="problem" role="alert" tabIndex={-1} data-problem="">
      {state.message}
    </p>
  ) : null;
}

type FieldProps = ComponentProps<'input'> & { name: string; label: ReactNode; hint?: string; state: FormState };

function describe(name: string, hint?: string, error?: string) {
  return [hint && `${name}-hint`, error && `${name}-err`].filter(Boolean).join(' ') || undefined;
}

export function Field({ name, label, hint, state, ...input }: FieldProps) {
  const error = state.errors?.[name];
  return (
    <div className="field">
      <label htmlFor={name}>{label}</label>
      {hint && (
        <span className="hint" id={`${name}-hint`}>
          {hint}
        </span>
      )}
      <input id={name} name={name} required aria-invalid={error ? true : false} aria-describedby={describe(name, hint, error)} defaultValue={state.values?.[name] ?? ''} {...input} />
      <FieldError name={name} error={error} />
    </div>
  );
}

export function FieldError({ name, error }: { name: string; error?: string }) {
  return error ? (
    <p id={`${name}-err`} className="error">
      {error}
    </p>
  ) : null;
}

/** A password box with a button to show what was typed. What was typed is never sent back to the page after a mistake. */
export function PasswordField({ name, label, hint, state, autoComplete }: { name: string; label: string; hint?: string; state: FormState; autoComplete: 'new-password' | 'current-password' }) {
  const [shown, setShown] = useState(false);
  const error = state.errors?.[name];
  return (
    <div className="field">
      <label htmlFor={name}>{label}</label>
      {hint && (
        <span className="hint" id={`${name}-hint`}>
          {hint}
        </span>
      )}
      <div className="with-toggle">
        <input id={name} name={name} type={shown ? 'text' : 'password'} autoComplete={autoComplete} autoCapitalize="none" spellCheck={false} required maxLength={255} aria-invalid={error ? true : false} aria-describedby={describe(name, hint, error)} />
        <button type="button" aria-pressed={shown} aria-label={`Show: ${label}`} onClick={() => setShown(!shown)}>
          {shown ? 'Hide' : 'Show'}
        </button>
      </div>
      <FieldError name={name} error={error} />
    </div>
  );
}
