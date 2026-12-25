'use client';

import Link from 'next/link';
import { useActionState } from 'react';
import { cancelMyBooking, changeMyPassword, checkMyPayment, closeMyAccount, newConnectCode, payForBooking, registerAccount, saveMyPhone, signInAccount, type CodeState } from '@/app/account/actions';
import { formatTime, latestBirthDate, type FormState } from '@/lib/account';
import { Field, FieldError, FormMessage, PasswordField, useProblemFocus } from './form-parts';

const initial: FormState = {};
const EMAIL = { type: 'email', autoComplete: 'username', autoCorrect: 'off', autoCapitalize: 'none', spellCheck: false, maxLength: 255 } as const;

export function SignInForm({ next }: { next: string }) {
  const [state, action, pending] = useActionState(signInAccount, initial);
  const form = useProblemFocus(state);
  return (
    <form ref={form} action={action} noValidate>
      <FormMessage state={state} />
      <input type="hidden" name="next" value={next} />
      <Field name="email" label="Email" state={state} {...EMAIL} enterKeyHint="next" />
      <PasswordField name="password" label="Password" state={state} autoComplete="current-password" />
      <button className="btn block" type="submit" disabled={pending}>
        {pending ? 'Signing in…' : 'Sign in'}
      </button>
    </form>
  );
}

export function RegisterForm({ next }: { next: string }) {
  const [state, action, pending] = useActionState(registerAccount, initial);
  const form = useProblemFocus(state);
  const err = state.errors ?? {};
  return (
    <form ref={form} action={action} noValidate>
      <FormMessage state={state} />
      <input type="hidden" name="next" value={next} />
      <p className="meta">Use your real details: the hospital matches your name and date of birth to your record. Every field is needed.</p>
      <div className="two">
        <Field name="first_name" label="First name" state={state} type="text" autoComplete="given-name" maxLength={60} />
        <Field name="last_name" label="Last name" state={state} type="text" autoComplete="family-name" maxLength={60} />
      </div>
      <Field name="email" label="Email" hint="You sign in with this." state={state} {...EMAIL} />
      <PasswordField name="password" label="Password" hint="At least 10 characters, with letters and at least one number." state={state} autoComplete="new-password" />
      <Field name="phone" label="Mobile number" hint="The hospital may call you on this number. Example: 0803 123 4567" state={state} type="tel" inputMode="tel" autoComplete="tel" maxLength={20} />
      <Field name="date_of_birth" label="Date of birth" hint="You must be 18 or older." state={state} type="date" autoComplete="bday" min="1900-01-02" max={latestBirthDate()} />
      <fieldset aria-describedby={err.sex ? 'sex-err' : undefined}>
        <legend>Sex</legend>
        <div className="radios">
          {['female', 'male'].map((s) => (
            <label key={s}>
              <input type="radio" name="sex" value={s} required defaultChecked={state.values?.sex === s} aria-invalid={err.sex ? true : undefined} /> {s === 'female' ? 'Female' : 'Male'}
            </label>
          ))}
        </div>
        <FieldError name="sex" error={err.sex} />
      </fieldset>
      <div className="field">
        <label className="check">
          <input type="checkbox" name="consent" required defaultChecked={state.values?.consent === 'on'} aria-invalid={err.consent ? true : false} aria-describedby={err.consent ? 'consent-err' : undefined} />
          <span>
            I agree that Salora keeps these details for my account and passes them to a hospital when I book there. I have read the <Link href="/privacy">privacy notice</Link>.
          </span>
        </label>
        <FieldError name="consent" error={err.consent} />
      </div>
      <button className="btn block" type="submit" disabled={pending}>
        {pending ? 'Creating your account…' : 'Create account'}
      </button>
    </form>
  );
}

function BookingButton({ reference, run, label, busy, danger }: { reference: string; run: typeof payForBooking; label: string; busy: string; danger?: boolean }) {
  const [state, action, pending] = useActionState(run, initial);
  const form = useProblemFocus(state);
  return (
    <form ref={form} action={action}>
      <FormMessage state={state} />
      <input type="hidden" name="reference" value={reference} />
      <button className={danger ? 'btn danger' : 'btn'} type="submit" disabled={pending}>
        {pending ? busy : label}
      </button>
    </form>
  );
}
export const PayButton = ({ reference, amount }: { reference: string; amount: string }) => <BookingButton reference={reference} run={payForBooking} label={`Pay ${amount}`} busy="Opening the payment page…" />;
export const CheckPaymentButton = ({ reference }: { reference: string }) => <BookingButton reference={reference} run={checkMyPayment} label="I have paid: check again" busy="Checking…" />;
export const CancelButton = ({ reference }: { reference: string }) => <BookingButton reference={reference} run={cancelMyBooking} label="Yes, cancel this booking" busy="Cancelling…" danger />;

export function ConnectCode() {
  const [state, action, pending] = useActionState<CodeState, FormData>(newConnectCode, {});
  return (
    <form action={action}>
      <FormMessage state={state} />
      <div aria-live="polite">
        {state.code && state.expires_at && (
          <div className="success">
            <p style={{ margin: 0 }}>Your code</p>
            <p className="ref" aria-label={`Your code is ${state.code.replace('-', '').split('').join(' ')}`}>
              {state.code}
            </p>
            <p style={{ margin: 0 }}>Works once, until {formatTime(state.expires_at)}. Show it only to staff at the hospital&rsquo;s desk.</p>
          </div>
        )}
      </div>
      <div className="actions">
        <button className="btn" type="submit" disabled={pending}>
          {pending ? 'Making a code…' : state.code ? 'Get a new code' : 'Get a code'}
        </button>
      </div>
    </form>
  );
}

export function PhoneForm({ phone }: { phone: string }) {
  const [state, action, pending] = useActionState(saveMyPhone, { values: { phone } });
  const form = useProblemFocus(state);
  return (
    <form ref={form} action={action} noValidate>
      <FormMessage state={state} />
      <Field name="phone" label="Mobile number" state={state} type="tel" inputMode="tel" autoComplete="tel" maxLength={20} />
      <button className="btn secondary" type="submit" disabled={pending}>
        Save number
      </button>
    </form>
  );
}

export function PasswordForm({ email }: { email: string }) {
  const [state, action, pending] = useActionState(changeMyPassword, initial);
  const form = useProblemFocus(state);
  return (
    <form ref={form} action={action} noValidate>
      <FormMessage state={state} />
      {/* Tells a password manager whose password this is. */}
      <input type="hidden" name="username" autoComplete="username" value={email} readOnly />
      <PasswordField name="current_password" label="Current password" state={state} autoComplete="current-password" />
      <PasswordField name="password" label="New password" hint="At least 10 characters, with letters and at least one number." state={state} autoComplete="new-password" />
      <button className="btn secondary" type="submit" disabled={pending}>
        Change password
      </button>
    </form>
  );
}

export function CloseForm() {
  const [state, action, pending] = useActionState(closeMyAccount, initial);
  const form = useProblemFocus(state);
  return (
    <form ref={form} action={action} noValidate>
      <FormMessage state={state} />
      <PasswordField name="close_password" label="Your password, to confirm" state={state} autoComplete="current-password" />
      <button className="btn danger" type="submit" disabled={pending}>
        Close my account
      </button>
    </form>
  );
}
