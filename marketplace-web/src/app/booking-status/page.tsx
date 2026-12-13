import type { Metadata } from 'next';
import { LookupForm } from '@/components/lookup-form';

export const metadata: Metadata = { title: 'Check a booking request', robots: { index: false, follow: false } };

export default function BookingStatusPage() {
  return (
    <div className="narrow">
      <h1>Check a booking request</h1>
      <p>Enter the reference you were given and the mobile number you used. Both must match.</p>
      <LookupForm />
    </div>
  );
}
