import { PHASE_DEVELOPMENT_SERVER, PHASE_PRODUCTION_BUILD, PHASE_PRODUCTION_SERVER } from 'next/constants';
import { describe, expect, it } from 'vitest';
import config from '../../next.config';

async function policy(phase: string) {
  const rule = (await config(phase).headers!()).find((r) => r.source === '/:path*');
  return rule!.headers.find((h) => h.key === 'Content-Security-Policy')!.value;
}

describe('content security policy', () => {
  it.each([PHASE_PRODUCTION_BUILD, PHASE_PRODUCTION_SERVER])('never allows eval on a built site (%s)', async (phase) => {
    expect(await policy(phase)).not.toContain('unsafe-eval');
  });

  it('allows eval under next dev only, and changes nothing else', async () => {
    const development = await policy(PHASE_DEVELOPMENT_SERVER);
    expect(development).toContain("script-src 'self' 'unsafe-inline' 'unsafe-eval';");
    expect(development.replace(" 'unsafe-eval'", '')).toBe(await policy(PHASE_PRODUCTION_SERVER));
  });
});
