import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const read = (path: string) => readFileSync(join(process.cwd(), path), 'utf8').replaceAll('\r\n', '\n');
const css = read('src/app/tokens.css');
const colour = (name: string) => {
  const hex = new RegExp(`--${name}: (#[0-9a-f]{3,6});`).exec(css)?.[1];
  if (!hex) throw new Error(`--${name} is not a colour in tokens.css`);
  return hex.length === 4 ? `#${[...hex.slice(1)].map((c) => c + c).join('')}` : hex;
};

/** The contrast between two colours, as WCAG defines it. */
function contrast(a: string, b: string) {
  const light = (hex: string) => {
    const [r, g, bl] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r! + 0.7152 * g! + 0.0722 * bl!;
  };
  const [x, y] = [light(a), light(b)].sort((p, q) => q - p);
  return (x! + 0.05) / (y! + 0.05);
}

describe('design tokens', () => {
  it.each([
    ['ink', ['surface', 'bg', 'brand-soft']],
    ['text', ['surface', 'bg', 'brand-faint', 'off']],
    ['muted', ['surface', 'bg', 'brand-faint', 'brand-soft']],
    ['brand-strong', ['surface', 'bg', 'brand-faint', 'brand-soft']],
    ['accent-text', ['surface', 'bg', 'accent-soft']],
    ['good-text', ['surface', 'bg', 'good-soft']],
    ['warn-text', ['surface', 'bg', 'warn-soft']],
    ['bad', ['surface', 'bg', 'bad-soft']],
    ['bad-press', ['surface', 'bg', 'bad-soft']],
    ['info-text', ['surface', 'bg', 'info-soft']],
    ['on-dark', ['indigo']],
  ])('%s can be read on every surface it is used on', (words, backs) => {
    for (const back of backs) expect(contrast(colour(words), colour(back)), `${words} on ${back}`).toBeGreaterThanOrEqual(4.5);
  });

  it.each(['brand', 'brand-strong', 'brand-press', 'accent', 'indigo', 'bad', 'bad-press'])('white can be read on %s', (back) => {
    expect(contrast('#ffffff', colour(back))).toBeGreaterThanOrEqual(4.5);
  });

  it('field borders and the focus ring can be seen', () => {
    expect(contrast(colour('field-line'), colour('surface'))).toBeGreaterThanOrEqual(3);
    expect(contrast(colour('focus'), colour('bg'))).toBeGreaterThanOrEqual(3);
  });

  it('the gradient behind white words only uses colours white can be read on', () => {
    const band = /--band: ([^;]+);/.exec(css)![1]!;
    const stops = band.match(/#[0-9a-f]{6}/g)!;
    expect(stops.length).toBeGreaterThan(1);
    for (const stop of stops) expect(contrast('#ffffff', stop), stop).toBeGreaterThanOrEqual(4.5);
  });

  it('the admin portal has the same tokens', () => {
    expect(read('../admin-web/src/app/tokens.css')).toBe(css);
  });

  it('every token the two stylesheets use exists', () => {
    for (const sheet of ['src/app/globals.css', '../admin-web/src/app/globals.css']) {
      const text = read(sheet);
      const known = new Set([...`${css}${text}`.matchAll(/--([a-z0-9-]+):/g)].map((m) => m[1]));
      known.add('font-jakarta'); // set by next/font
      // The portal's tables carry their column headings in --h1, --h2 and so on, for the cards on a phone: set by the Table component, not by a stylesheet.
      if (sheet.includes('admin-web') && read('../admin-web/src/components/ui.tsx').includes('`--h${i + 1}`')) for (let n = 1; n <= 9; n++) known.add(`h${n}`);
      expect([...text.matchAll(/var\(--([a-z0-9-]+)/g)].map((m) => m[1]).filter((name) => !known.has(name)), sheet).toEqual([]);
    }
  });
});
