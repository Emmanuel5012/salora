import type { MetadataRoute } from 'next';
import { searchFacilities } from '@/lib/api';
import { siteUrl } from '@/lib/config';

export const dynamic = 'force-dynamic';

/** The static pages plus one entry per listed facility. If the API cannot be reached, the static pages are still returned. */
export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const base = siteUrl();
  const entries: MetadataRoute.Sitemap = ['', '/facilities', '/doctors', '/medicines', '/services', '/insurance', '/care/ambulance', '/care/home-care', '/care/telemedicine', '/care/packages', '/about', '/privacy'].map((p) => ({ url: `${base}${p}`, changeFrequency: 'weekly' as const }));
  try {
    for (let page = 1; page <= 25; page++) {
      const res = await searchFacilities({ page });
      for (const f of res.data) entries.push({ url: `${base}/facilities/${f.slug}`, changeFrequency: 'weekly' as const });
      if (page * res.meta.per_page >= res.meta.total) break;
    }
  } catch {
    // Listing pages are left out until the API answers.
  }
  return entries;
}
