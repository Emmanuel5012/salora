'use client';

import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Icon } from './icon';

type Connection = { saveData?: boolean; effectiveType?: string };

/**
 * A short silent film over its still picture ([children]). Nothing of it is fetched until it is in view, and it starts by itself only for people
 * who have not asked for less movement and are not saving data or on a slow line. The button stops it, and starts it for everyone else.
 */
export function Clip({ name, children }: { name: string; children: ReactNode }) {
  const film = useRef<HTMLVideoElement>(null);
  const wanted = useRef(false);
  const [state, setState] = useState<'off' | 'still' | 'playing'>('off');   // off: no script yet, so no button that would do nothing

  useEffect(() => {
    const video = film.current!;
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    const line = (navigator as Navigator & { connection?: Connection }).connection;
    wanted.current = !calm.matches && !line?.saveData && !/2g|3g/.test(line?.effectiveType ?? '');
    video.muted = true;
    setState('still');
    const seen = new IntersectionObserver(([entry]) => (entry!.isIntersecting && wanted.current ? void video.play().catch(() => {}) : video.pause()), { threshold: 0.4 });
    seen.observe(video);
    const settle = () => {
      if (!calm.matches) return;
      wanted.current = false;
      video.pause();
    };
    calm.addEventListener('change', settle);
    return () => {
      seen.disconnect();
      calm.removeEventListener('change', settle);
    };
  }, []);

  const toggle = () => {
    const video = film.current!;
    wanted.current = video.paused;
    if (video.paused) void video.play().catch(() => {});
    else video.pause();
  };

  return (
    <div className="clip">
      {children}
      <video ref={film} muted loop playsInline preload="none" width={1280} height={720} aria-hidden="true" tabIndex={-1} onPlaying={() => setState('playing')} onPause={() => setState('still')}>
        <source src={`/media/${name}.webm`} type='video/webm; codecs="av01.0.05M.08"' />
        <source src={`/media/${name}.mp4`} type="video/mp4" />
      </video>
      {state !== 'off' && (
        <button className="icon-button" type="button" aria-label={state === 'playing' ? 'Pause the video' : 'Play the video'} onClick={toggle}>
          <Icon name={state === 'playing' ? 'pause' : 'play'} />
        </button>
      )}
    </div>
  );
}
