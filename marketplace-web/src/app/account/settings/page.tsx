import type { Metadata } from 'next';
import { AccountPage } from '@/components/account';
import { CloseForm, PasswordForm, PhoneForm } from '@/components/account-forms';
import { Problem } from '@/components/problem';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { me } from '@/lib/patient-api';
import type { Account } from '@/lib/patient-types';
import { asPatient } from '@/lib/session';

export const metadata: Metadata = { title: 'My details' };

export default async function SettingsPage() {
  let a: Account;
  try {
    a = await asPatient('/account/settings', me);
  } catch (e) {
    if (!(e instanceof ApiError)) throw e;
    return (
      <AccountPage title="My details" here="/account/settings">
        <Problem error={e} />
      </AccountPage>
    );
  }
  return (
    <AccountPage title="My details" here="/account/settings">
      <div className="cols">
        <div className="panel">
          <dl className="facts">
            <div>
              <dt>Name</dt>
              <dd>
                {a.first_name} {a.last_name}
              </dd>
            </div>
            <div>
              <dt>Date of birth</dt>
              <dd>{formatDate(a.date_of_birth)}</dd>
            </div>
            <div>
              <dt>Email</dt>
              <dd>{a.email}</dd>
            </div>
          </dl>
          <p className="meta" style={{ marginTop: '0.8rem' }}>
            Hospitals match these to your record, so they cannot be changed here.
          </p>
          <PhoneForm phone={a.phone} />
        </div>
        <div className="panel">
          <h2 style={{ marginTop: 0 }}>Password</h2>
          <PasswordForm email={a.email} />
        </div>
      </div>
      <details className="quiet" style={{ marginTop: '1.5rem' }}>
        <summary>Close my account</summary>
        <p>This erases your details from Salora and disconnects every hospital. It cannot be undone. Hospitals keep their own medical records about you, as they must by law. Cancel any upcoming bookings first.</p>
        <CloseForm />
      </details>
    </AccountPage>
  );
}
