'use client';

import Link from 'next/link';
import { useActionState } from 'react';
import { bookTime } from '@/app/account/actions';
import { formatTime, type FormState } from '@/lib/account';
import type { Slot } from '@/lib/patient-types';
import { FieldError, FormMessage, useProblemFocus } from './form-parts';

const initial: FormState = {};

export function TimeForm({ slug, hospital, dayLabel, slots, services, serviceId, payable }: { slug: string; hospital: string; dayLabel: string; slots: Slot[]; services: { id: string; label: string }[]; serviceId?: string; payable: boolean }) {
  const [state, action, pending] = useActionState(bookTime, initial);
  const form = useProblemFocus(state);
  const err = state.errors ?? {};
  const v = state.values ?? {};
  return (
    <form ref={form} action={action} noValidate>
      <FormMessage state={state} />
      <input type="hidden" name="slug" value={slug} />
      <fieldset aria-describedby={err.slot_id ? 'slot_id-err' : undefined}>
        <legend>Free times on {dayLabel}</legend>
        <div className="times">
          {slots.map((s) => (
            <label key={s.id}>
              <input type="radio" name="slot_id" value={s.id} required defaultChecked={v.slot_id === s.id} aria-invalid={err.slot_id ? true : undefined} />
              <span>
                {formatTime(s.starts_at)}
                {s.doctor && <small>{s.doctor}</small>}
              </span>
            </label>
          ))}
        </div>
        <FieldError name="slot_id" error={err.slot_id} />
      </fieldset>
      <div className="field">
        <label htmlFor="service_id">What is the visit for?</label>
        <select id="service_id" name="service_id" required defaultValue={v.service_id ?? serviceId ?? ''} aria-invalid={err.service_id ? true : false} aria-describedby={err.service_id ? 'service_id-err' : undefined}>
          <option value="" disabled>
            Choose a service
          </option>
          {services.map((s) => (
            <option key={s.id} value={s.id}>
              {s.label}
            </option>
          ))}
        </select>
        <FieldError name="service_id" error={err.service_id} />
      </div>
      <div className="field">
        <label htmlFor="note">Note for the hospital</label>
        <span className="hint" id="note-hint">
          Optional. Do not write medical details here. Up to 300 characters.
        </span>
        <textarea id="note" name="note" maxLength={300} defaultValue={v.note ?? ''} aria-invalid={err.note ? true : false} aria-describedby={err.note ? 'note-hint note-err' : 'note-hint'} />
        <FieldError name="note" error={err.note} />
      </div>
      <div className="field">
        <label className="check">
          <input type="checkbox" name="consent" required defaultChecked={v.consent === 'on'} aria-invalid={err.consent ? true : false} aria-describedby={err.consent ? 'consent-err' : undefined} />
          <span>
            I agree that my name, phone number, date of birth and sex are sent to {hospital} for this booking. I have read the <Link href="/privacy">privacy notice</Link>.
          </span>
        </label>
        <FieldError name="consent" error={err.consent} />
      </div>
      <button className="btn block" type="submit" disabled={pending}>
        {pending ? 'Booking…' : 'Book this time'}
      </button>
      <p className="meta" style={{ marginTop: '0.8rem' }}>
        {payable ? 'If the service has a price to pay online, you pay on the next page. ' : ''}The hospital then confirms. It is not final until they do.
      </p>
    </form>
  );
}
