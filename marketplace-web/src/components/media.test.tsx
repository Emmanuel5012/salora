import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderToString } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PHOTOS, type PhotoName } from '@/lib/photos';
import { Clip } from './clip';
import { Photo } from './photo';

const root = process.cwd();
const read = (path: string) => readFileSync(join(root, path), 'utf8').replaceAll('\r\n', '\n');
const files = readdirSync(join(root, 'public/media'));
const names = Object.keys(PHOTOS) as PhotoName[];

describe('the picture files', () => {
  const record = read('../documentation/DESIGN_ASSETS_AND_ATTRIBUTION.md');

  it.each(names)('%s is there in every size and its source is on record', (name) => {
    for (const file of [`${name}-480.avif`, `${name}-960.avif`, `${name}-960.webp`]) expect(files).toContain(file);
    expect(record).toMatch(new RegExp(`\\| \`${name}\` \\|.*https://www\\.pexels\\.com/.*\\| Pexels License \\|`));
  });

  it('has no file that nothing uses', () => {
    const known = new Set([...names.flatMap((n) => [`${n}-480.avif`, `${n}-960.avif`, `${n}-960.webp`]), 'consultation-1440.avif', 'home-care.webm', 'home-care.mp4']);
    expect(files.filter((f) => !known.has(f))).toEqual([]);
  });

  it('stays small enough for a phone on mobile data', () => {
    for (const file of files) expect(statSync(join(root, 'public/media', file)).size, file).toBeLessThan(/\.(webm|mp4)$/.test(file) ? 600_000 : 60_000);
  });
});

describe('Photo', () => {
  const img = (html: string) => new DOMParser().parseFromString(html, 'text/html');

  it('waits until it is nearly in view, keeps its space and says nothing', () => {
    const { container } = render(<Photo name="doctor" sizes="20rem" />);
    const picture = container.querySelector('img')!;
    expect(picture).toHaveAttribute('loading', 'lazy');
    expect(picture).toHaveAttribute('width', '960');
    expect(picture).toHaveAttribute('height', '640');
    expect(picture).toHaveAttribute('alt', '');
  });

  it('comes first at the top of the home page, but is not fetched on a phone', () => {
    const page = img(renderToString(<Photo name="consultation" sizes="40vw" hero />));
    const picture = page.querySelector('img')!;
    expect(picture.getAttribute('fetchpriority')).toBe('high');
    expect(picture.hasAttribute('loading')).toBe(false);
    const phone = page.querySelector('source')!;
    expect(phone.media).toBe('(max-width: 47.99rem)');
    expect(phone.srcset).toMatch(/^data:/);
  });

  it.each(['src/components/facility.tsx', 'src/components/hits.tsx', 'src/components/saved-list.tsx', 'src/app/facilities/[slug]/page.tsx', 'src/app/facilities/[slug]/doctors/[id]/page.tsx'])('is never used for a real listing: %s', (file) => {
    expect(read(file)).not.toMatch(/<Photo|photo=/);
  });
});

describe('Clip', () => {
  let look: (seen: boolean) => void;
  let calm: boolean;
  const film = () => document.querySelector('video')!;

  beforeEach(() => {
    calm = false;
    vi.stubGlobal('IntersectionObserver', class {
      constructor(tell: (entries: { isIntersecting: boolean }[]) => void) { look = (isIntersecting) => act(() => tell([{ isIntersecting }])); }
      observe() {}
      disconnect() {}
    });
    vi.stubGlobal('matchMedia', () => ({ matches: calm, addEventListener() {}, removeEventListener() {} }));
    let paused = true;
    vi.spyOn(HTMLMediaElement.prototype, 'paused', 'get').mockImplementation(() => paused);
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(async function (this: HTMLMediaElement) { paused = false; this.dispatchEvent(new Event('playing')); });
    vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(function (this: HTMLMediaElement) { paused = true; this.dispatchEvent(new Event('pause')); });
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('starts without sound only once it is in view, and stops when it is not', () => {
    render(<Clip name="home-care">still</Clip>);
    expect(film()).toHaveAttribute('preload', 'none');
    expect(film().paused).toBe(true);
    look(true);
    expect(film().paused).toBe(false);
    expect(film().muted).toBe(true);
    look(false);
    expect(film().paused).toBe(true);
  });

  it('can be paused, and then stays paused', async () => {
    render(<Clip name="home-care">still</Clip>);
    look(true);
    await userEvent.click(screen.getByRole('button', { name: 'Pause the video' }));
    expect(film().paused).toBe(true);
    look(false);
    look(true);
    expect(film().paused).toBe(true);
    expect(screen.getByRole('button', { name: 'Play the video' })).toBeInTheDocument();
  });

  it.each([
    ['asked for less movement', () => { calm = true; }],
    ['is saving data', () => { vi.stubGlobal('navigator', Object.assign(Object.create(navigator), { connection: { saveData: true } })); }],
    ['is on a slow line', () => { vi.stubGlobal('navigator', Object.assign(Object.create(navigator), { connection: { effectiveType: '3g' } })); }],
  ])('waits to be asked when the visitor %s', (_, set) => {
    set();
    render(<Clip name="home-care">still</Clip>);
    look(true);
    expect(film().paused).toBe(true);
    act(() => screen.getByRole('button', { name: 'Play the video' }).click());
    expect(film().paused).toBe(false);
  });

  it('shows the still picture and no dead button before the script runs', () => {
    const html = renderToString(<Clip name="home-care">still</Clip>);
    expect(html).toContain('still');
    expect(html).not.toContain('<button');
    expect(html).not.toContain('autoplay');
  });
});

describe('movement', () => {
  it('happens only for people who have not asked for less of it', () => {
    let css = read('src/app/globals.css').replace(/\/\*[\s\S]*?\*\//g, '');
    for (const start of ['@media (prefers-reduced-motion: no-preference) {', '@keyframes ']) {
      for (let at = css.indexOf(start); at >= 0; at = css.indexOf(start)) {
        let end = css.indexOf('{', at) + 1;
        for (let depth = 1; depth > 0; end++) depth += css[end] === '{' ? 1 : css[end] === '}' ? -1 : 0;
        css = css.slice(0, at) + css.slice(end);
      }
    }
    expect([...css.matchAll(/(animation|(?<!over)scroll-behavior|@view-transition)[^;{]*/g)].map((m) => m[0].trim()).filter((rule) => !/^animation: none/.test(rule))).toEqual([]);
  });
});
