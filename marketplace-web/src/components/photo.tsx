import { ViewTransition } from 'react';
import { PHOTOS, type PhotoName } from '@/lib/photos';

const NOTHING = 'data:image/gif;base64,R0lGODlhAQABAAAAACw=';

/**
 * One of the site's own pictures. Decorative, so it has no words of its own: what it stands for is written beside it. Its frame keeps a tint for
 * while it loads or if it cannot. [sizes] is how wide it is shown.
 *
 * The picture at the top of the home page is [hero]: fetched before the rest, and not at all on a phone, where it is not shown. Every other one
 * waits until it is nearly in view. [travels]: the same picture on the next page grows out of this one; use it once on a page.
 */
export function Photo({ name, sizes, hero, travels }: { name: PhotoName; sizes: string; hero?: boolean; travels?: boolean }) {
  const at = (width: number) => `/media/${name}-${width}.avif ${width}w`;
  const picture = (
    <picture className="photo">
      {hero && <source media="(max-width: 47.99rem)" srcSet={NOTHING} />}
      <source type="image/avif" srcSet={[at(480), at(960), hero && at(1440)].filter(Boolean).join(', ')} sizes={sizes} />
      <img src={`/media/${name}-960.webp`} alt="" width={960} height={640} style={{ objectPosition: PHOTOS[name] }} decoding="async" {...(hero ? { fetchPriority: 'high' } : { loading: 'lazy' })} />
    </picture>
  );
  return travels ? (
    <ViewTransition name={`photo-${name}`} share="travel" default="none">
      {picture}
    </ViewTransition>
  ) : (
    picture
  );
}
