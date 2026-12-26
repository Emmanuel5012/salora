import Link from 'next/link';
import type { ReactNode } from 'react';
import { categoryLabel, typeLabel } from '@/lib/format';
import { withParams } from '@/lib/query';
import type { Meta } from '@/lib/types';
import { Icon } from './icon';

export function StateSelect({ states, value, form }: { states: string[]; value?: string; form?: string }) {
  return <Choice id="state" label="State" value={value} any="All of Nigeria" options={states.map((s) => [s, s])} form={form} />;
}

export function Choice({ id, name = id, label, value, any = 'Any', options, form }: { id: string; name?: string; label: string; value?: string; any?: string; options: [string, string][]; form?: string }) {
  return (
    <div className="field">
      <label htmlFor={id}>{label}</label>
      <select id={id} name={name} defaultValue={value ?? ''} form={form}>
        <option value="">{any}</option>
        {options.map(([v, text]) => (
          <option key={v} value={v}>
            {text}
          </option>
        ))}
      </select>
    </div>
  );
}

/**
 * The main search of a results page, always in view: what, where, and on small screens the button that opens the other filters. Its boxes belong to
 * the filter form below (the form attribute), so everything chosen is sent together, and it works without a script.
 */
export function MainSearch({ label, value, placeholder, states, state, count = 0, required, minLength }: { label: string; value?: string; placeholder: string; states?: string[]; state?: string; count?: number; required?: boolean; minLength?: number }) {
  return (
    <div className="searchbar slim" role="search" aria-label={label}>
      <div className="field grow">
        <label htmlFor="q">{label}</label>
        <input id="q" type="search" name="q" form="filters" defaultValue={value ?? ''} maxLength={80} minLength={minLength} required={required} placeholder={placeholder} enterKeyHint="search" />
      </div>
      {states && <StateSelect states={states} value={state} form="filters" />}
      <button className="btn" type="submit" form="filters">
        <Icon name="search" />
        <span>Search</span>
      </button>
      <button className="btn secondary filter-open" type="button" popoverTarget="filters">
        <Icon name="sliders" />
        Filters{count > 0 ? ` (${count})` : ''}
      </button>
    </div>
  );
}

/**
 * The filters of a results page: beside the results on a wide screen, a sheet opened by a button on a small one (a native popover, no script).
 * A plain GET form, so searching works without JavaScript and the address can be shared.
 */
export function FilterPanel({ action, label, clear = action, children }: { action: string; label: string; clear?: string; children: ReactNode }) {
  return (
    <form id="filters" popover="auto" action={action} method="get" className="filters panel" aria-label={label}>
      <div className="filter-head">
        <h2>Filters</h2>
        <button className="icon-button close" type="button" popoverTarget="filters" popoverTargetAction="hide" aria-label="Close the filters">
          <Icon name="close" />
        </button>
      </div>
      {children}
      <div className="actions">
        <a className="btn secondary" href={clear}>
          Clear
        </a>
        <button className="btn" type="submit">
          Show results
        </button>
      </div>
    </form>
  );
}

/** The filters in use, each a link that takes it off. */
export function Applied({ base, values, words }: { base: string; values: Record<string, string | boolean | undefined>; words: Record<string, string | undefined> }) {
  const on = Object.entries(words).filter(([k, text]) => text && values[k]);
  if (on.length === 0) return null;
  return (
    <ul className="applied" aria-label="Filters in use">
      {on.map(([k, text]) => (
        <li key={k}>
          <Link href={withParams(base, values, { [k]: undefined })} prefetch={false}>
            <span className="sr-only">Remove: </span>
            {text}
            <Icon name="close" />
          </Link>
        </li>
      ))}
    </ul>
  );
}

export function Check({ name, checked, children }: { name: string; checked?: boolean; children: ReactNode }) {
  return (
    <label className="check">
      <input type="checkbox" name={name} value="1" defaultChecked={checked} />
      <span>{children}</span>
    </label>
  );
}

export interface FacilityValues {
  q?: string;
  state?: string;
  city?: string;
  type?: string;
  service_category?: string;
  insurer?: string;
  emergency?: boolean;
  verified?: boolean;
  bookable?: boolean;
}

export function FacilityFilters({ meta, values, insurers = [] }: { meta: Meta; values: FacilityValues; insurers?: string[] }) {
  const listed = values.insurer && !insurers.includes(values.insurer) ? [values.insurer, ...insurers] : insurers;
  return (
    <FilterPanel action="/facilities" label="Filter hospitals and clinics">
      <div className="field">
        <label htmlFor="city">City</label>
        <input id="city" type="text" name="city" defaultValue={values.city ?? ''} maxLength={80} />
      </div>
      <Choice id="type" label="Kind of facility" value={values.type} options={meta.facility_types.map((t) => [t, typeLabel(t)])} />
      <Choice id="service_category" label="Service" value={values.service_category} options={meta.service_categories.map((c) => [c, categoryLabel(c)])} />
      {insurers.length > 0 ? (
        <Choice id="insurer" label="Insurance accepted" value={values.insurer} options={listed.map((n) => [n, n])} />
      ) : (
        <div className="field">
          <label htmlFor="insurer">Insurance accepted</label>
          <input id="insurer" type="text" name="insurer" defaultValue={values.insurer ?? ''} maxLength={100} />
        </div>
      )}
      <Check name="bookable" checked={values.bookable}>
        Can be booked on this website
      </Check>
      <Check name="verified" checked={values.verified}>
        Verified listings only
      </Check>
      <Check name="emergency" checked={values.emergency}>
        Has emergency services
      </Check>
    </FilterPanel>
  );
}
