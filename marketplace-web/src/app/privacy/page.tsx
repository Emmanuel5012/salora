import type { Metadata } from 'next';
import Link from 'next/link';
import { PageHead } from '@/components/states';
import { getMeta } from '@/lib/api';
import { operator } from '@/lib/config';

export const metadata: Metadata = { title: 'Privacy notice' };
export const dynamic = 'force-dynamic';

export default async function PrivacyPage() {
  let version = '';
  try {
    version = (await getMeta()).privacy_notice_version;
  } catch {
    version = '';
  }
  const op = operator();
  return (
    <div className="narrow prose">
      <PageHead title="Privacy notice" icon="shield">
        {version && `Version ${version}`}
      </PageHead>
      <p>
        This notice says what this website does with your information in plain words. It describes how the software is built to work; it is not legal advice, and the organisation that runs this site is responsible for keeping it accurate for its own situation.
      </p>

      <h2>Who runs this site</h2>
      {op.name ? (
        <p>
          This site is run by <strong>{op.name}</strong>
          {op.email && (
            <>
              . You can write to <a href={`mailto:${op.email}`}>{op.email}</a> about your information.
            </>
          )}
        </p>
      ) : (
        <p className="notice">The organisation that runs this site has not been named in its settings yet. It must be set before the site is used by the public.</p>
      )}

      <h2>Searching</h2>
      <p>You can search without giving any personal information. This site does not use advertising or analytics. It sets one cookie, and only if you sign in: it keeps you signed in for up to 14 days and is removed when you sign out.</p>
      <p>While you type in the main search box, what you type is sent to this website to suggest matches, before you press Search. If you press the heart on a hospital, clinic or pharmacy, it is saved in your own browser only: this website does not receive or keep your list.</p>
      <p>Your internet address is used to limit abuse (for example, someone sending hundreds of requests) and may appear in server logs, together with the address of the page you asked for, which includes what you searched for.</p>

      <h2>When you send a booking request</h2>
      <ul>
        <li>
          <strong>What we collect:</strong> your name, your mobile number, the day and time of day you prefer, the service you chose (if any), and the note you write (if any).
        </li>
        <li>
          <strong>Why:</strong> only so the facility can call you about your request. A request is not an appointment and creates no medical record.
        </li>
        <li>
          <strong>Who sees it:</strong> staff of the facility you chose. Nobody else at other facilities.
        </li>
        <li>
          <strong>How it is protected:</strong> your name, number and note are stored encrypted. We keep a scrambled form of your number so we can limit repeat requests and let you check your request.
        </li>
        <li>
          <strong>How long:</strong> a request nobody answers expires after 14 days. Your name, number and note are erased 90 days after a request is closed.
        </li>
        <li>
          <strong>Please do not</strong> put medical details in the note, and do not use this form in an emergency.
        </li>
      </ul>
      <p>
        We ask you to agree before sending, because the facility will use your number to contact you. This site cannot check that a number belongs to the person using it; facility staff confirm by calling.
      </p>

      <h2>If you make an account</h2>
      <ul>
        <li>
          <strong>What we keep:</strong> your name, email, mobile number, date of birth and sex, and your password in a form nobody can read back. Your name, number and date of birth are stored encrypted. You must be 18 or older.
        </li>
        <li>
          <strong>Why:</strong> to let you book a time, and so that a hospital can match you to your own record.
        </li>
        <li>
          <strong>When you book a time:</strong> the hospital you chose receives your name, number, date of birth, sex, and the note you write. Other hospitals do not.
        </li>
        <li>
          <strong>Your medical records:</strong> prescriptions, bills and lab results stay with the hospital. They are shown to you here only after that hospital&rsquo;s staff checked your identity at the desk and connected your account, and a lab result only after a clinician released it. This website does not keep a copy. The hospital&rsquo;s system notes each time you look.
        </li>
        <li>
          <strong>Closing your account</strong> (My details) erases what we keep about you and disconnects every hospital. Hospitals keep their own medical records, as the law requires of them. Details sent with a booking are erased 90 days after it is closed.
        </li>
      </ul>

      <h2>Paying online</h2>
      <p>
        Some hospitals ask you to pay when you book. You pay on the page of a payment company, not on this website: we never see or keep your card details. We give that company your email address, the amount and your booking reference. The money goes to the hospital, and if a paid booking does not go ahead the hospital returns it to you.
      </p>

      <h2>Checking a request</h2>
      <p>To check a request you give its reference and the number you used. The number is sent in the body of a request, never in a web address, and is not stored by this website.</p>

      <h2>Your choices</h2>
      <ul>
        <li>You can decline to agree and call the facility instead.</li>
        <li>To ask what is held about you or to have it erased earlier than 90 days, contact the operator above or call the facility, giving your reference.</li>
      </ul>

      <h2>What this site does not do</h2>
      <p>It does not give medical advice, keep card details, or share your details with advertisers. It does not verify the quality of care; a “verified” mark means the marketplace team checked the listing, not that treatment is guaranteed.</p>

      <p>
        <Link href="/about">How this site works</Link>
      </p>
    </div>
  );
}
