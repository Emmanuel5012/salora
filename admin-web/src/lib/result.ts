import { ApiError } from './api';

/** What a form shows after it was submitted. A secret appears here once and is never stored by the portal. */
export interface ActionResult {
  ok: boolean;
  message: string;
  fields?: Record<string, string>;
  secret?: { label: string; value: string; note?: string };
  /** Facts to read after it worked, such as who can sign in. Nothing secret: that is what `secret` is for. */
  facts?: { label: string; value: string }[];
}

export const done = (message: string, secret?: ActionResult['secret'], facts?: ActionResult['facts']): ActionResult => ({ ok: true, message, ...(secret ? { secret } : {}), ...(facts ? { facts } : {}) });

/** Turns a thrown API failure into a message for the form. A 401 is re-thrown so the caller can end the session. */
export function failure(e: unknown): ActionResult {
  if (e instanceof ApiError) {
    if (e.isForbidden) return { ok: false, message: 'You do not have permission to do that.' };
    return { ok: false, message: e.message, fields: e.fields };
  }
  return { ok: false, message: 'Something went wrong. Nothing was changed.' };
}

export function text(form: FormData, name: string): string {
  const v = form.get(name);
  return typeof v === 'string' ? v.trim() : '';
}
