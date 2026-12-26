import type { Metadata, Viewport } from 'next';
import { Plus_Jakarta_Sans } from 'next/font/google';
import type { ReactNode } from 'react';
import { SiteFooter, SiteHeader } from '@/components/chrome';
import { PageFeedback } from '@/components/page-feedback';
import { PageMotion } from '@/components/page-motion';
import { siteUrl } from '@/lib/config';
import './globals.css';

// Fetched once while building and served from this site afterwards: a visitor's browser never contacts Google.
const jakarta = Plus_Jakarta_Sans({ subsets: ['latin', 'latin-ext'], variable: '--font-jakarta', display: 'swap' });

export const metadata: Metadata = {
  metadataBase: new URL(siteUrl()),
  title: { default: 'Salora: find a hospital, doctor, pharmacy or lab in Nigeria', template: '%s · Salora' },
  description: 'Search hospitals, clinics, doctors, pharmacies and laboratories across Nigeria, find a medicine or a test, and send a booking request.',
  openGraph: { type: 'website', locale: 'en_NG', siteName: 'Salora' },
  robots: { index: true, follow: true },
};

export const viewport: Viewport = { width: 'device-width', initialScale: 1, themeColor: '#2d2c72' };

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="en-NG" className={jakarta.variable} data-scroll-behavior="smooth">
      <body>
        <a className="skip" href="#content">
          Skip to the content
        </a>
        <SiteHeader />
        <main id="content" tabIndex={-1}>
          <PageMotion>{children}</PageMotion>
        </main>
        <SiteFooter />
        <PageFeedback />
      </body>
    </html>
  );
}
