import type { Metadata } from 'next';
import Link from 'next/link';
import { SignInForm } from '@/components/account-forms';
import { AuthFrame } from '@/components/auth-frame';
import { registerHref, safeNext } from '@/lib/next-path';

export const metadata: Metadata = { title: 'Sign in' };

export default async function SignInPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  const next = safeNext(raw.next);
  return (
    <AuthFrame
      title="Sign in"
      intro={
        raw.closed === '1' && (
          <p className="success" role="status">
            Your account is closed and your details were erased.
          </p>
        )
      }
      after={
        <>
          <p style={{ marginTop: '1rem' }}>
            New here? <Link href={registerHref(next)}>Create an account</Link>. It is free.
          </p>
          <p className="meta">Forgot your password? It cannot be reset online yet{/* needs an email provider */}. Please contact the operator named in the <Link href="/privacy">privacy notice</Link>.</p>
          <p className="meta">Hospital staff: this page is for patients. Use your hospital&rsquo;s own sign-in.</p>
        </>
      }
    >
      <SignInForm next={next} />
    </AuthFrame>
  );
}
