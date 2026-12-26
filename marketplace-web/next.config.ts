import type { NextConfig } from 'next';
import { PHASE_DEVELOPMENT_SERVER } from 'next/constants';

// Security headers for a public site that handles a phone number: no framing, no sniffing, no referrer leakage, no powerful browser features.
// The content security policy allows inline scripts and styles because Next.js emits them; tightening that needs a per-request nonce.
// React's development tools need eval(). It is allowed only under `next dev`; a built site never sends it.
const csp = (development: boolean) => [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${development ? " 'unsafe-eval'" : ''}`,
  "style-src 'self' 'unsafe-inline'",
  "img-src 'self' data:",
  "font-src 'self'",
  "connect-src 'self'",
  // The payment page is the one place a form here may lead to: without JavaScript, pressing Pay is a form that ends up there.
  "form-action 'self' https://checkout.paystack.com",
  "frame-ancestors 'none'",
  "base-uri 'self'",
  "object-src 'none'",
].join('; ');

const config = (phase: string): NextConfig => ({
  output: 'standalone',     // a self-contained server for container images
  poweredByHeader: false,
  reactStrictMode: true,
  async headers() {
    return [
      {
        source: '/:path*',
        headers: [
          { key: 'Content-Security-Policy', value: csp(phase === PHASE_DEVELOPMENT_SERVER) },
          { key: 'X-Content-Type-Options', value: 'nosniff' },
          { key: 'X-Frame-Options', value: 'DENY' },
          { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
          { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=(), payment=()' },
        ],
      },
    ];
  },
});

export default config;
