'use client';

import Link from 'next/link';
import { typeLabel } from '@/lib/format';
import { useSaved } from '@/lib/saved';
import { ResultCard } from './facility';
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
        <ResultCard
          key={p.slug}
          mark={<Mark name={p.name} type={p.type} />}
          extra={<SaveButton place={p} />}
          head={
            <>
              <h2>
                <Link className="card-link" href={`/facilities/${p.slug}`}>
                  {p.name}
                </Link>
              </h2>
              <p className="meta">
                {typeLabel(p.type)} · {p.city}, {p.state}
              </p>
            </>
          }
        />
      ))}
    </ul>
  );
}
