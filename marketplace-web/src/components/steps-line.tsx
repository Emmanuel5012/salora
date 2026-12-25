import type { Step } from '@/lib/account';
import { Icon } from './icon';

const SAID = { done: 'done', now: 'now', todo: 'still to come', stopped: 'stopped' } as const;

/** Where a booking has got to. The state is written out for screen readers, not left to colour. */
export function StepsLine({ steps, label = 'Progress' }: { steps: Step[]; label?: string }) {
  return (
    <ol className="steps-line" aria-label={label}>
      {steps.map((s, n) => (
        <li key={s.label} className={s.state === 'todo' ? undefined : s.state}>
          <span className="dot" aria-hidden="true">
            {s.state === 'done' ? <Icon name="check" /> : s.state === 'stopped' ? <Icon name="close" /> : n + 1}
          </span>
          {s.label}
          <span className="sr-only"> ({SAID[s.state]})</span>
        </li>
      ))}
    </ol>
  );
}
