import type { MetadataRoute } from 'next';
import { siteUrl } from '@/lib/config';

export default function robots(): MetadataRoute.Robots {
  return { rules: [{ userAgent: '*', allow: '/', disallow: ['/booking-status', '/facilities/*/book', '/account', '/search', '/suggest', '/saved'] }], sitemap: `${siteUrl()}/sitemap.xml` };
}
