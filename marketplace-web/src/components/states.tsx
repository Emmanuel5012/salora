import type { ReactNode } from 'react';
import { Icon, type IconName } from './icon';

/** Nothing to show, said kindly, with a way forward. */
export function Empty({ icon = 'search', title, children, actions }: { icon?: IconName; title: string; children?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="empty">
      <span className="mark round">
        <Icon name={icon} />
      </span>
      <h2>{title}</h2>
      {children && <p>{children}</p>}
      {actions && <div className="actions">{actions}</div>}
    </div>
  );
}

export function PageHead({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="page-head">
      <h1>{title}</h1>
      {children && <p>{children}</p>}
    </div>
  );
}

export function Info({ children }: { children: ReactNode }) {
  return (
    <p className="info">
      <Icon name="info" />
      <span>{children}</span>
    </p>
  );
}
