'use client';

import Link from 'next/link';
import { useActionState, useState, type FormEvent, type ReactNode } from 'react';
import { bookTime } from '@/app/account/actions';
import { formatTime, partOfDay, type FormState } from '@/lib/account';
import type { Slot } from '@/lib/patient-types';
import { FieldError, FormMessage, useProblemFocus } from './form-parts';

const initial: FormState = {};

export interface BookableService {
  id: string;
  /** In the list, with how it is paid for. */
  label: string;
  /** In the summary, on its own. */
  name?: string;
  /** What the summary says about paying, for example "₦5,000, on the next page". */
  pay?: string;
}

/**
 * The booking on one page: the choices on the left, and beside them (below them on a phone) what has been chosen so far with the button that books it.
 * Every line of the summary is there from the start, so the consent box and the button never move while someone is choosing.
 * [days] is the row of days, which are links, so it also works without a script; only the summary needs one.
 */
export function TimeForm({ slug, hospital, dayLabel, slots, services, serviceId, payable, days }: { slug: string; hospital: string; dayLabel: string; slots: Slot[]; services: BookableService[]; serviceId?: string; payable: boolean; days?: ReactNode }) {
  const [state, action, pending] = useActionState(bookTime, initial);
  const form = useProblemFocus(state);
  const err = state.errors ?? {};
  const v = state.values ?? {};
  const [chosen, setChosen] = useState({ slot: '', service: serviceId ?? '' });
  const look = (e: FormEvent<HTMLFormElement>) => {
    const now = new FormData(e.currentTarget);
    setChosen({ slot: String(now.get('slot_id') ?? ''), service: String(now.get('service_id') ?? '') });
  };
  const slot = slots.find((s) => s.id === chosen.slot);
  const service = services.find((s) => s.id === chosen.service);
  const only = slots.every((s) => s.doctor === slots[0]?.doctor) ? slots[0]?.doctor : null;       // said once, not on every button
  const parts = (['Morning', 'Afternoon', 'Evening'] as const).map((name) => ({ name, list: slots.filter((s) => partOfDay(s.starts_at) === name) })).filter((p) => p.list.length > 0);

  return (
    <form ref={form} action={action} onChange={look} noValidate className="booking">
      <div className="choices">
        <FormMessage state={state} />
        {days}
        <input type="hidden" name="slug" value={slug} />
        <div className="panel">
          <fieldset aria-describedby={err.slot_id ? 'slot_id-err' : undefined}>
            <legend>Free times on {dayLabel}</legend>
            {only && <p className="meta">All with {only}</p>}
            {parts.map((p) => (
              <div key={p.name} role="group" aria-label={p.name} className="part">
                <p aria-hidden="true">{p.name}</p>
                <div className={only || !p.list.some((s) => s.doctor) ? 'times short' : 'times'}>
                  {p.list.map((s) => (
                    <label key={s.id}>
                      <input type="radio" name="slot_id" value={s.id} required defaultChecked={v.slot_id === s.id} aria-invalid={err.slot_id ? true : undefined} />
                      <span>
                        {formatTime(s.starts_at)}
                        {s.doctor && !only && <small>{s.doctor}</small>}
                      </span>
                    </label>
                  ))}
                </div>
              </div>
            ))}
            <FieldError name="slot_id" error={err.slot_id} />
          </fieldset>
          <div className="field">
            <label htmlFor="service_id">What is the visit for?</label>
            {/* The key matters: after a mistake React puts a form back to how it started, and a list only learns its new start when it is made again. */}
            <select key={v.service_id} id="service_id" name="service_id" required defaultValue={v.service_id ?? serviceId ?? ''} aria-invalid={err.service_id ? true : false} aria-describedby={err.service_id ? 'service_id-err' : undefined}>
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
        </div>
      </div>

      <div className="panel summary" role="group" aria-labelledby="summary">
        <h2 id="summary">Your booking</h2>
        <dl className="facts">
          <Line label="Where">{hospital}</Line>
          <Line label="Day">{dayLabel}</Line>
          <Line label="Time" todo="Choose a time">
            {slot && formatTime(slot.starts_at)}
          </Line>
          {slots.some((s) => s.doctor) && (
            <Line label="With" todo={slot ? 'The hospital decides' : 'Not chosen yet'}>
              {slot?.doctor}
            </Line>
          )}
          <Line label="For" todo="Choose a service">
            {service && (service.name ?? service.label)}
          </Line>
          <Line label="To pay" todo="Not chosen yet">
            {service?.pay}
          </Line>
        </dl>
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
        <p className="meta">{payable ? 'If the service has a price to pay online, you pay on the next page. ' : ''}The hospital then confirms. It is not final until they do.</p>
      </div>
    </form>
  );
}

function Line({ label, todo, children }: { label: string; todo?: string; children?: ReactNode }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd className={children ? undefined : 'todo'}>{children || todo}</dd>
    </div>
  );
}
