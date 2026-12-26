import type { ReactNode } from 'react';
import { Icon, type IconName } from './icon';
import { Photo } from './photo';

const POINTS: [IconName, string, string][] = [
  ['calendar', 'Book a real time', 'See a hospital’s free times, pick one, and follow it until the hospital confirms.'],
  ['file', 'See your records', 'Prescriptions, bills and released lab results, from hospitals that have checked who you are.'],
  ['shield', 'Shared only when you book', 'A hospital gets your details when you book there. No adverts, no tracking.'],
];

/** Signing in and joining: the form, and beside it what an account is for. On a phone the form comes first. */
export function AuthFrame({ title, intro, children, after }: { title: string; intro?: ReactNode; children: ReactNode; after?: ReactNode }) {
  return (
    <div className="wrap auth">
      <div>
        <h1>{title}</h1>
        {intro}
        <div className="panel">{children}</div>
        {after}
      </div>
      <section aria-labelledby="why">
        <Photo name="call" sizes="(min-width: 56rem) 30rem, 1px" />
        <h2 id="why">What your account is for</h2>
        <ul>
          {POINTS.map(([icon, head, text]) => (
            <li key={head}>
              <Icon name={icon} />
              <div>
                <h3>{head}</h3>
                <p>{text}</p>
              </div>
            </li>
          ))}
        </ul>
      </section>
    </div>
  );
}
