import type { Metadata } from 'next';
import Link from 'next/link';
import { RegisterForm } from '@/components/account-forms';
import { AuthFrame } from '@/components/auth-frame';
import { safeNext, signInHref } from '@/lib/next-path';

export const metadata: Metadata = { title: 'Create an account' };

export default async function RegisterPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const next = safeNext((await searchParams).next);
  return (
    <AuthFrame
      title="Create an account"
      intro={
        <p>
          It is free. Already have one? <Link href={signInHref(next)}>Sign in</Link>.
        </p>
      }
    >
      <RegisterForm next={next} />
    </AuthFrame>
  );
}
