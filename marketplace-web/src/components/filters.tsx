import { categoryLabel, typeLabel } from '@/lib/format';
import type { Meta } from '@/lib/types';

export function StateSelect({ states, value, id = 'state', label = 'State' }: { states: string[]; value?: string; id?: string; label?: string }) {
  return (
    <div className="field">
      <label htmlFor={id}>{label}</label>
      <select id={id} name="state" defaultValue={value ?? ''}>
        <option value="">All of Nigeria</option>
        {states.map((s) => (
          <option key={s} value={s}>
            {s}
          </option>
        ))}
      </select>
    </div>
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
}

/** A plain GET form: searching works without JavaScript and the address can be shared. */
export function FacilityFilters({ meta, values }: { meta: Meta; values: FacilityValues }) {
  return (
    <form action="/facilities" method="get" className="panel" aria-label="Search hospitals and clinics">
      <div className="filters">
        <div className="field">
          <label htmlFor="q">Name, service or area</label>
          <input id="q" type="search" name="q" defaultValue={values.q ?? ''} maxLength={80} placeholder="For example: maternity, Ikeja" />
        </div>
        <StateSelect states={meta.states} value={values.state} />
        <div className="field">
          <label htmlFor="city">City</label>
          <input id="city" type="text" name="city" defaultValue={values.city ?? ''} maxLength={80} />
        </div>
        <div className="field">
          <label htmlFor="type">Kind of facility</label>
          <select id="type" name="type" defaultValue={values.type ?? ''}>
            <option value="">Any</option>
            {meta.facility_types.map((t) => (
              <option key={t} value={t}>
                {typeLabel(t)}
              </option>
            ))}
          </select>
        </div>
        <div className="field">
          <label htmlFor="service_category">Service</label>
          <select id="service_category" name="service_category" defaultValue={values.service_category ?? ''}>
            <option value="">Any</option>
            {meta.service_categories.map((c) => (
              <option key={c} value={c}>
                {categoryLabel(c)}
              </option>
            ))}
          </select>
        </div>
        <div className="field">
          <label htmlFor="insurer">Insurance accepted</label>
          <input id="insurer" type="text" name="insurer" defaultValue={values.insurer ?? ''} maxLength={100} />
        </div>
        <div className="checks">
          <label className="check">
            <input type="checkbox" name="emergency" value="1" defaultChecked={values.emergency} /> Has emergency services
          </label>
          <label className="check">
            <input type="checkbox" name="verified" value="1" defaultChecked={values.verified} /> Verified listings only
          </label>
        </div>
      </div>
      <div className="actions">
        <button className="btn" type="submit">
          Search
        </button>
        <a className="btn secondary" href="/facilities">
          Clear
        </a>
      </div>
    </form>
  );
}
