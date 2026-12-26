import type { Metadata } from 'next';
import Link from 'next/link';
import { PageHead } from '@/components/states';

export const metadata: Metadata = { title: 'How this site works' };

export default function AboutPage() {
  return (
    <div className="narrow prose">
      <PageHead title="How this site works" icon="info" photo="advice">
        Salora is a directory of health facilities in Nigeria. Facilities choose to be listed, write their own details, and are checked by the marketplace team before they appear.
      </PageHead>

      <h2>What “verified” means</h2>
      <p>A verified listing has been checked by the marketplace team. It is not a promise about the quality of care, and details such as opening hours can change. Always call to confirm.</p>

      <h2>Doctors</h2>
      <p>A hospital or clinic lists its doctors, with each doctor’s agreement, and gives their details. Salora does not check a doctor’s registration. Ask the facility if you want to be sure.</p>

      <h2>What is not here yet</h2>
      <p>There are no ratings or reviews, and no video visits or ambulance booking. Listings have no photos, so you see the first letters of a name instead.</p>

      <h2>Pictures</h2>
      <p>The photos and the short film on this site are stock pictures from Pexels. They show the kind of care a page is about. The people and places in them are not hospitals, doctors or patients on Salora.</p>

      <h2>Medicines</h2>
      <p>
        Pharmacies can say which medicines they keep. The site shows only a rough status (reported in stock, low or out) and when it was last reported. It never shows quantities or prices, and the status may be out of date. Controlled medicines are never listed. Medicines that need a prescription are marked.
      </p>

      <h2>Booking requests</h2>
      <p>You send a request with your name, number and preferred day. The facility calls you to agree a time. <strong>Nothing is booked until the facility confirms.</strong> Requests are not verified by text message or by a puzzle, so the facility confirms by phone. You can check your request here with its reference and your number.</p>

      <h2>Booking a time</h2>
      <p>
        Some hospitals show their free times. With a free account you pick one, pay online if the hospital asks for it, and the hospital confirms. <strong>It is final when the hospital confirms.</strong> You can cancel from your account.
      </p>

      <h2>Your records</h2>
      <p>
        Your account can also show your prescriptions, bills and lab results. A hospital must first connect you: go to its desk with your ID and show the code from <Link href="/account/connect">Connect a hospital</Link>.
      </p>

      <h2>Emergencies</h2>
      <p>
        This website is not for emergencies. Call <a href="tel:112">112</a> or go to the nearest emergency department. Some listings show “Emergency services”: that is information from the facility, not a guarantee that someone is available right now.
      </p>

      <p>
        <Link href="/privacy">Read the privacy notice</Link>
      </p>
    </div>
  );
}
