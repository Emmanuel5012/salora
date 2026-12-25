'use client';

import Link from 'next/link';
import { typeLabel } from '@/lib/format';
import { useSaved } from '@/lib/saved';
import { Mark } from './icon';
import { SaveButton } from './save-button';
import { Empty } from './states';

export function SavedList() {
  const saved = useSaved();
  if (saved === null) return <span className="skeleton" style={{ height: '7rem' }} aria-hidden="true" />;
  if (saved.length === 0)
    return (
      <Empty
        icon="heart"
        title="Nothing saved yet"
        actions={
          <Link className="btn" href="/facilities">
            Find a hospital or clinic
          </Link>
        }
      >
        Press the heart on a hospital, clinic or pharmacy to keep it here.
      </Empty>
    );
  return (
    <ul className="cards">
      {saved.map((p) => (
        <li key={p.slug} className="card provider">
          <div className="card-top">
            <Mark name={p.name} type={p.type} />
            <div>
              <h2>
                <Link href={`/facilities/${p.slug}`}>{p.name}</Link>
              </h2>
              <p className="meta">
                {typeLabel(p.type)} · {p.city}, {p.state}
              </p>
            </div>
          </div>
          <SaveButton place={p} />
        </li>
      ))}
    </ul>
  );
}
