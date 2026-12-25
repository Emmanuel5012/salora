import type { Metadata } from 'next';
import Link from 'next/link';
import { StepsLine } from '@/components/steps-line';
import { requestSteps } from '@/lib/account';

export const metadata: Metadata = { title: 'Request sent', robots: { index: false, follow: false } };

export default async function SentPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const raw = await searchParams;
  const ref = typeof raw.ref === 'string' && /^BK-[A-Z0-9]{4,12}$/.test(raw.ref) ? raw.ref : null;
  const to = typeof raw.to === 'string' ? raw.to.slice(0, 120) : 'the facility';
  return (
    <div className="narrow">
      <h1>Your request was sent</h1>
      <StepsLine steps={requestSteps('new')} label="Where your request is" />
      <div className="success" role="status">
        <p style={{ margin: 0 }}>Sent to {to}</p>
        {ref && (
          <>
            <p className="ref" aria-label={`Your reference is ${ref.split('').join(' ')}`}>
              {ref}
            </p>
            <p style={{ margin: 0 }}>Keep this reference. You will need it, and the mobile number you gave, to check the answer.</p>
          </>
        )}
      </div>
      <h2>What happens next</h2>
      <ul>
        <li>The facility will call the number you gave to confirm a time. <strong>This is not a confirmed appointment yet.</strong></li>
        <li>If they cannot offer a time, you will be told when you call or check below.</li>
        <li>Requests that are not answered expire after 14 days.</li>
      </ul>
      <p className="notice">If you feel very unwell, do not wait: call <a href="tel:112">112</a> or go to the nearest emergency department.</p>
      <div className="actions">
        <Link className="btn" href="/booking-status">
          Check the answer
        </Link>
        <Link className="btn secondary" href="/facilities">
          Back to the directory
        </Link>
      </div>
    </div>
  );
}
