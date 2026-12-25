import type { Metadata } from 'next';
import { PrescriptionCard } from '@/components/account';
import { RecordsPage } from '@/components/records-page';
import { prescriptions } from '@/lib/patient-api';

export const metadata: Metadata = { title: 'Prescriptions' };

export default function Page() {
  return <RecordsPage title="Prescriptions" here="/account/prescriptions" what="prescriptions" load={prescriptions} intro={<p>Follow what your doctor or pharmacist told you. If something here looks different, ask them before you take it.</p>} item={(p, n) => <PrescriptionCard key={n} p={p} />} />;
}
