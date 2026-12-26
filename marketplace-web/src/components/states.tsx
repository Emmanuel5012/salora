import type { ReactNode } from 'react';
import type { PhotoName } from '@/lib/photos';
import { Icon, type IconName } from './icon';
import { Photo } from './photo';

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

/** The top of a page of results or help: what it is, and (in [below]) the search for it. From a tablet up, [photo] takes the place of the icon. */
export function PageHead({ title, icon, photo, below, children }: { title: ReactNode; icon?: IconName; photo?: PhotoName; below?: ReactNode; children?: ReactNode }) {
  return (
    <div className={photo ? 'page-head pictured' : 'page-head'}>
      {photo && <Photo name={photo} sizes="(min-width: 48rem) 38rem, 1px" travels />}
      <div className="words">
        <h1>{title}</h1>
        {children && <p>{children}</p>}
      </div>
      {icon && (
        <span className="page-art" aria-hidden="true">
          <Icon name={icon} />
        </span>
      )}
      {below}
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
