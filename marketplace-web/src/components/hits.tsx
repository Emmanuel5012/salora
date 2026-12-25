import { AVAILABILITY, categoryLabel, formatNaira, howLongAgo, prettyPhone, telHref, turnaround } from '@/lib/format';
import type { MedicineHit, ServiceHit } from '@/lib/types';
import { At, BookLink } from './facility';
import { Icon, type IconName } from './icon';

const CATEGORY_ICON: Record<string, IconName> = { laboratory: 'flask', imaging: 'scan', diagnostics: 'scan', pharmacy: 'pill', dental: 'tooth', emergency: 'alert', consultation: 'doctor' };

export function ServiceCard({ h, as: Heading = 'h2' }: { h: ServiceHit; as?: 'h2' | 'h3' }) {
  const s = h.service;
  const eta = turnaround(s.turnaround_hours);
  return (
    <li className="card provider">
      <div>
        <div className="card-top">
          <span className="mark amber" aria-hidden="true">
            <Icon name={CATEGORY_ICON[s.category] ?? 'clipboard'} />
          </span>
          <div>
            <Heading>{s.name}</Heading>
            <p className="meta">{categoryLabel(s.category)}</p>
          </div>
        </div>
        {s.description && <p>{s.description}</p>}
        {s.prep_instructions && (
          <p>
            <strong>Before you come: </strong>
            {s.prep_instructions}
          </p>
        )}
        <ul className="facts-line">
          <li>
            <Icon name="hospital" />
            <At f={h.facility} />
          </li>
          {eta && (
            <li>
              <Icon name="clock" />
              <span>{eta}</span>
            </li>
          )}
        </ul>
      </div>
      <div className="side">
        <p>{s.price_from_minor !== null ? <span className="fee">from {formatNaira(s.price_from_minor)}</span> : <span className="meta">Ask for the price</span>}</p>
        <div className="actions">
          <BookLink f={h.facility} query={`?service=${s.id}`} />
        </div>
      </div>
    </li>
  );
}

export function MedicineCard({ m, as: Heading = 'h2' }: { m: MedicineHit; as?: 'h2' | 'h3' }) {
  const a = AVAILABILITY[m.availability] ?? { label: m.availability, tone: 'warn' as const };
  return (
    <li className="card provider">
      <div>
        <div className="card-top">
          <span className="mark violet" aria-hidden="true">
            <Icon name="pill" />
          </span>
          <div>
            <Heading>{m.medicine}</Heading>
            <p className="meta">Reported {howLongAgo(m.as_of)}</p>
          </div>
        </div>
        <ul className="badges">
          <li className={`badge ${a.tone}`}>{a.label}</li>
          {m.requires_prescription && (
            <li className="badge">
              <Icon name="file" />
              Prescription needed
            </li>
          )}
        </ul>
        <ul className="facts-line">
          <li>
            <Icon name="pin" />
            <At f={m.facility} />
          </li>
        </ul>
      </div>
      <div className="side">
        {m.facility.phone && (
          <div className="actions">
            <a className="btn" href={telHref(m.facility.phone)}>
              <Icon name="phone" />
              Call {prettyPhone(m.facility.phone)}
            </a>
          </div>
        )}
      </div>
    </li>
  );
}
