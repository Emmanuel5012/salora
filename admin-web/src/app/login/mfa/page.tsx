'use client';

import { useActionState } from 'react';
import { verifyMfa } from '../../actions';

export default function MfaPage() {
  const [state, action, pending] = useActionState(verifyMfa, null);
  return (
    <main className="narrow" id="content">
      <h1>Two-step sign-in</h1>
      <p className="lead">Enter the 6-digit code from your authenticator app, or a recovery code.</p>
      <form action={action} className="card stack">
        <label className="field"><span>Code</span><input name="code" inputMode="numeric" autoComplete="one-time-code" required /></label>
        <button className="btn" type="submit" disabled={pending}>{pending ? 'Checking…' : 'Continue'}</button>
        {state && !state.ok && <p role="alert" className="msg bad">{state.message}</p>}
      </form>
    </main>
  );
}
