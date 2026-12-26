import type { Metadata } from 'next';
import { SavedList } from '@/components/saved-list';
import { Info, PageHead } from '@/components/states';

export const metadata: Metadata = { title: 'Saved places', robots: { index: false, follow: false } };

export default function SavedPage() {
  return (
    <div className="narrow">
      <PageHead title="Saved places" icon="heart">
        The hospitals, clinics and pharmacies you want to find again.
      </PageHead>
      <SavedList />
      <noscript>
        <p className="notice">Saving places needs JavaScript.</p>
      </noscript>
      <Info>These are kept only in this browser, on this device. Clearing your browsing data removes them. On a shared computer or phone, other people can see them.</Info>
    </div>
  );
}
