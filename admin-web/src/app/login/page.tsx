'use client';

import { useActionState } from 'react';
import { login } from '../actions';

export default function LoginPage() {
  const [state, action, pending] = useActionState(login, null);
  return (
    <main className="narrow" id="content">
      <h1>Sign in</h1>
      <p className="lead">Salora administration. Use your staff account.</p>
      <form action={action} className="card stack">
        <label className="field"><span>Email</span><input name="email" type="email" required autoComplete="username" /></label>
        <label className="field"><span>Password</span><input name="password" type="password" required autoComplete="current-password" /></label>
        <button className="btn" type="submit" disabled={pending}>{pending ? 'Signing in…' : 'Sign in'}</button>
        {state && !state.ok && <p role="alert" className="msg bad">{state.message}</p>}
      </form>
    </main>
  );
}
