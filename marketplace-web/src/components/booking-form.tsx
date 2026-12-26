'use client';

import Link from 'next/link';
import { useActionState } from 'react';
import { sendBookingRequest, type BookingState } from '@/app/facilities/[slug]/book/actions';
import { lagosDate, WINDOWS } from '@/lib/booking';

interface Option {
  id: string;
  label: string;
}

const initial: BookingState = {};

export function BookingForm({ slug, services, providers, serviceId, providerId }: { slug: string; services: Option[]; providers: Option[]; serviceId?: string; providerId?: string }) {
  const [state, action, pending] = useActionState(sendBookingRequest, initial);
  const v = state.values ?? {};
  const err = state.errors ?? {};
  const invalid = (k: keyof typeof err) => (err[k] ? true : undefined);

  return (
    <form action={action} noValidate aria-describedby={state.message ? 'form-problem' : undefined}>
      <input type="hidden" name="slug" value={slug} />
      {state.message && (
        <p id="form-problem" className="problem" role="alert">
          {state.message}
        </p>
      )}
      {Object.keys(err).length > 0 && (
        <p className="problem" role="alert">
          Please fix the highlighted fields.
        </p>
      )}

      <div className="field">
        <label htmlFor="name">Your name</label>
        <input id="name" name="name" type="text" autoComplete="name" required maxLength={100} defaultValue={v.name ?? ''} aria-invalid={invalid('name')} aria-describedby={err.name ? 'name-err' : undefined} />
        {err.name && (
          <p id="name-err" className="error">
            {err.name}
          </p>
        )}
      </div>

      <div className="field">
        <label htmlFor="phone">
          Mobile number
          <span className="hint">The facility calls you on this number. Example: 0803 123 4567</span>
        </label>
        <input id="phone" name="phone" type="tel" inputMode="tel" autoComplete="tel" required maxLength={20} defaultValue={v.phone ?? ''} aria-invalid={invalid('phone')} aria-describedby={err.phone ? 'phone-err' : undefined} />
        {err.phone && (
          <p id="phone-err" className="error">
            {err.phone}
          </p>
        )}
      </div>

      <div className="field">
        <label htmlFor="preferred_date">Preferred date</label>
        <input id="preferred_date" name="preferred_date" type="date" required min={lagosDate(0)} max={lagosDate(60)} defaultValue={v.preferred_date ?? ''} aria-invalid={invalid('preferred_date')} aria-describedby={err.preferred_date ? 'date-err' : undefined} />
        {err.preferred_date && (
          <p id="date-err" className="error">
            {err.preferred_date}
          </p>
        )}
      </div>

      <fieldset aria-describedby={err.preferred_window ? 'window-err' : undefined}>
        <legend>Preferred time of day</legend>
        <div className="radios">
          {WINDOWS.map((w) => (
            <label key={w.value}>
              <input type="radio" name="preferred_window" value={w.value} defaultChecked={(v.preferred_window ?? 'any') === w.value} /> {w.label}
            </label>
          ))}
        </div>
        {err.preferred_window && (
          <p id="window-err" className="error">
            {err.preferred_window}
          </p>
        )}
      </fieldset>

      {services.length > 0 && (
        <div className="field">
          <label htmlFor="service_id">
            Service <span className="hint">Optional</span>
          </label>
          {/* The key matters: after a mistake React puts a form back to how it started, and a list only learns its new start when it is made again. */}
          <select key={v.service_id} id="service_id" name="service_id" defaultValue={v.service_id ?? serviceId ?? ''}>
            <option value="">Not sure / general visit</option>
            {services.map((s) => (
              <option key={s.id} value={s.id}>
                {s.label}
              </option>
            ))}
          </select>
        </div>
      )}

      {providers.length > 0 && (
        <div className="field">
          <label htmlFor="provider_id">
            Doctor <span className="hint">Optional</span>
          </label>
          <select key={v.provider_id} id="provider_id" name="provider_id" defaultValue={v.provider_id ?? providerId ?? ''}>
            <option value="">No preference</option>
            {providers.map((p) => (
              <option key={p.id} value={p.id}>
                {p.label}
              </option>
            ))}
          </select>
        </div>
      )}

      <div className="field">
        <label htmlFor="note">
          Note for the facility <span className="hint">Optional. Do not write medical details here. Up to 300 characters.</span>
        </label>
        <textarea id="note" name="note" maxLength={300} defaultValue={v.note ?? ''} aria-invalid={invalid('note')} />
        {err.note && <p className="error">{err.note}</p>}
      </div>

      {/* A field people never see. A program that fills in every field fills this one too, and its request is quietly dropped. */}
      <div className="hp" aria-hidden="true">
        <label htmlFor="company">Company</label>
        <input id="company" name="company" type="text" tabIndex={-1} autoComplete="off" defaultValue="" />
      </div>

      <div className="field">
        <label className="check">
          <input type="checkbox" name="consent" defaultChecked={v.consent ?? false} aria-invalid={invalid('consent')} aria-describedby={err.consent ? 'consent-err' : undefined} />
          <span>
            I agree that this facility may contact me on this number about my request, and I have read the <Link href="/privacy">privacy notice</Link>.
          </span>
        </label>
        {err.consent && (
          <p id="consent-err" className="error">
            {err.consent}
          </p>
        )}
      </div>

      <button className="btn block" type="submit" disabled={pending}>
        {pending ? 'Sending…' : 'Send request'}
      </button>
      <p className="meta" style={{ marginTop: '0.8rem' }}>
        This is a request, not a confirmed appointment. The facility has not been told your medical history.
      </p>
    </form>
  );
}
