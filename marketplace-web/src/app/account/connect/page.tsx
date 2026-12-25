import type { Metadata } from 'next';
import { AccountPage } from '@/components/account';
import { ConnectCode } from '@/components/account-forms';
import { me } from '@/lib/patient-api';
import { asPatient } from '@/lib/session';

export const metadata: Metadata = { title: 'Connect a hospital' };

export default async function ConnectPage() {
  await asPatient('/account/connect', me);
  return (
    <AccountPage title="Connect a hospital" here="/account/connect">
      <div className="narrow" style={{ marginInline: 0 }}>
        <p>Your prescriptions, bills and released lab results stay hidden until the hospital has checked that you are you. You do this once at each hospital:</p>
        <ol>
          <li>Go to the hospital&rsquo;s front desk with your ID.</li>
          <li>Press the button below and show them the code. It works for 10 minutes.</li>
          <li>They check your ID and connect you.</li>
        </ol>
        <p className="notice">Never give this code to someone who calls or messages you. Whoever connects it decides whose records you see, so it is only for the desk.</p>
        <ConnectCode />
      </div>
    </AccountPage>
  );
}
