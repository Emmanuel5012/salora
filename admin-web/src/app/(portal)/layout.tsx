import type { ReactNode } from 'react';
import { Shell } from '@/components/nav';
import { requireViewer } from '@/lib/auth';

export const dynamic = 'force-dynamic';

export default async function PortalLayout({ children }: { children: ReactNode }) {
  const viewer = await requireViewer();
  return <Shell viewer={viewer}>{children}</Shell>;
}
