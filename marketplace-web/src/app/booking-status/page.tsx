import type { Metadata } from 'next';
import { LookupForm } from '@/components/lookup-form';
import { PageHead } from '@/components/states';

export const metadata: Metadata = { title: 'Check a booking request', robots: { index: false, follow: false } };

export default function BookingStatusPage() {
  return (
    <div className="narrow">
      <PageHead title="Check a booking request" icon="calendar">
        Enter the reference you were given and the mobile number you used. Both must match.
      </PageHead>
      <LookupForm />
    </div>
  );
}
