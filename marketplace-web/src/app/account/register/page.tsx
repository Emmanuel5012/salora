import type { Metadata } from 'next';
import Link from 'next/link';
import { RegisterForm } from '@/components/account-forms';
import { safeNext, signInHref } from '@/lib/next-path';

export const metadata: Metadata = { title: 'Create an account' };

export default async function RegisterPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const next = safeNext((await searchParams).next);
  return (
    <div className="narrow">
      <h1>Create an account</h1>
      <p>
        With an account you can book a real time at a hospital and see your records from hospitals that connect you. Already have one? <Link href={signInHref(next)}>Sign in</Link>.
      </p>
      <div className="panel">
        <RegisterForm next={next} />
      </div>
    </div>
  );
}
