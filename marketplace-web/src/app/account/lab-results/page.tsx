import type { Metadata } from 'next';
import { LabCard } from '@/components/account';
import { RecordsPage } from '@/components/records-page';
import { labResults } from '@/lib/patient-api';

export const metadata: Metadata = { title: 'Lab results' };

export default function Page() {
  return (
    <RecordsPage
      title="Lab results"
      here="/account/lab-results"
      what="released lab results"
      load={labResults}
      intro={<p>A result appears here after a clinician has released it to you. A result outside the usual range does not always mean something is wrong: talk to your clinician about what it means for you.</p>}
      item={(r, n) => <LabCard key={n} r={r} />}
    />
  );
}
