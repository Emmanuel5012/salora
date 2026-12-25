'use client';

import { useActionState } from 'react';
import { checkBookingStatus, type LookupState } from '@/app/booking-status/actions';
import { requestSteps } from '@/lib/account';
import { formatDate, formatDateTime } from '@/lib/format';
import { StepsLine } from './steps-line';

const initial: LookupState = {};

const STATUS_TEXT: Record<string, { title: string; body: string; tone: 'good' | 'warn' | 'bad' | 'plain' }> = {
  new: { title: 'Waiting for the facility', body: 'The facility has your request and has not answered yet. They will call the number you gave.', tone: 'plain' },
  confirmed: { title: 'The facility offered a time', body: 'They will also call you. Please keep your phone on.', tone: 'good' },
  declined: { title: 'The facility could not offer this', body: 'You can request another day or try another facility.', tone: 'warn' },
  cancelled: { title: 'This request was cancelled', body: 'It will not be answered. You can send a new one.', tone: 'warn' },
  expired: { title: 'This request expired', body: 'It was not answered within 14 days. Please send a new request or call the facility.', tone: 'warn' },
};

export function LookupForm() {
  const [state, action, pending] = useActionState(checkBookingStatus, initial);
  const e = state.errors ?? {};
  const r = state.result;
  const s = r ? (STATUS_TEXT[r.status] ?? { title: r.status, body: '', tone: 'plain' as const }) : null;

  return (
    <>
      <form action={action} noValidate className="panel">
        {state.message && (
          <p className="problem" role="alert">
            {state.message}
          </p>
        )}
        <div className="field">
          <label htmlFor="reference">Reference</label>
          <input id="reference" name="reference" type="text" autoCapitalize="characters" autoComplete="off" defaultValue={state.values?.reference ?? ''} aria-invalid={e.reference ? true : undefined} aria-describedby={e.reference ? 'ref-err' : undefined} placeholder="BK-AB12CD34" />
          {e.reference && (
            <p id="ref-err" className="error">
              {e.reference}
            </p>
          )}
        </div>
        <div className="field">
          <label htmlFor="phone">
            Mobile number
            <span className="hint">The number you gave when you asked</span>
          </label>
          <input id="phone" name="phone" type="tel" inputMode="tel" autoComplete="tel" maxLength={20} aria-invalid={e.phone ? true : undefined} aria-describedby={e.phone ? 'phone-err' : undefined} />
          {e.phone && (
            <p id="phone-err" className="error">
              {e.phone}
            </p>
          )}
        </div>
        <button className="btn block" type="submit" disabled={pending}>
          {pending ? 'Checking…' : 'Check'}
        </button>
      </form>

      <div aria-live="polite">
        {state.notFound && (
          <p className="notice">No request matches that reference and number. Check both, or call the facility. For privacy we cannot say which one is wrong.</p>
        )}
        {r && s && (
          <div className="panel" style={{ marginTop: '1rem' }}>
            <StepsLine steps={requestSteps(r.status)} label="Where your request is" />
            <h2 style={{ marginTop: 0 }}>{s.title}</h2>
            <p>{s.body}</p>
            <dl className="facts">
              {r.facility && (
                <div>
                  <dt>Facility</dt>
                  <dd>{r.facility}</dd>
                </div>
              )}
              <div>
                <dt>You asked for</dt>
                <dd>{formatDate(r.preferred_date)}</dd>
              </div>
              {r.confirmed_for && (
                <div>
                  <dt>Time offered</dt>
                  <dd>{formatDateTime(r.confirmed_for)}</dd>
                </div>
              )}
              {r.message && (
                <div>
                  <dt>Message from the facility</dt>
                  <dd>{r.message}</dd>
                </div>
              )}
            </dl>
          </div>
        )}
      </div>
    </>
  );
}
