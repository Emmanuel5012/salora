import type { Metadata } from 'next';
import { BillCard } from '@/components/account';
import { RecordsPage } from '@/components/records-page';
import { bills } from '@/lib/patient-api';

export const metadata: Metadata = { title: 'Bills' };

export default function Page() {
  return <RecordsPage title="Bills" here="/account/bills" what="bills" load={bills} intro={<p>Hospital bills are paid at the hospital.</p>} item={(b, n) => <BillCard key={n} b={b} />} />;
}
