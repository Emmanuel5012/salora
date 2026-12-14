import { redirect } from 'next/navigation';
import { homePath, requireViewer } from '@/lib/auth';

export const dynamic = 'force-dynamic';

export default async function Home() {
  redirect(homePath((await requireViewer()).me));
}
