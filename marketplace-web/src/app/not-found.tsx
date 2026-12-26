import Link from 'next/link';
import { PageHead } from '@/components/states';

export default function NotFound() {
  return (
    <div className="narrow">
      <PageHead
        title="We could not find that page"
        icon="search"
        below={
          <div className="actions">
            <Link className="btn" href="/facilities">
              Search hospitals and clinics
            </Link>
            <Link className="btn secondary" href="/">
              Go to the home page
            </Link>
          </div>
        }
      >
        The facility may no longer be listed, or the address may be wrong.
      </PageHead>
    </div>
  );
}
