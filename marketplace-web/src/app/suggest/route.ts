import { ApiError, suggest } from '@/lib/api';
import { categoryLabel, typeLabel } from '@/lib/format';
import { toSuggestions } from '@/lib/search';
import { visitorIp } from '@/lib/server';

/** Suggestions for the search box. Only what is already public. Any trouble means no suggestions: the search itself still works. */
export async function GET(request: Request): Promise<Response> {
  const params = new URL(request.url).searchParams;
  const q = (params.get('q') ?? '').trim().slice(0, 80);
  const state = params.get('state')?.trim().slice(0, 40) || undefined;
  if (q.length < 2) return Response.json({ suggestions: [] });
  try {
    const found = toSuggestions(await suggest(q, state, await visitorIp()), state, { type: typeLabel, category: categoryLabel });
    return Response.json({ suggestions: found }, { headers: { 'Cache-Control': 'private, max-age=60' } });
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return Response.json({ suggestions: [] }, { headers: { 'Cache-Control': 'no-store' } });
  }
}
