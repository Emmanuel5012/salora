'use client';

import { toggleSaved, useSaved, type SavedPlace } from '@/lib/saved';
import { Icon } from './icon';
import { say } from './page-feedback';

export function SaveButton({ place }: { place: SavedPlace }) {
  const saved = useSaved()?.some((p) => p.slug === place.slug) ?? false;
  return (
    <button className="icon-button save" type="button" aria-pressed={saved} aria-label={`Save ${place.name}`} title={saved ? 'Saved' : 'Save'} onClick={() => say(toggleSaved(place) ? 'Saved on this device' : 'Removed from your saved places')}>
      <Icon name="heart" />
    </button>
  );
}
