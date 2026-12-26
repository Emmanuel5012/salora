import type { Metadata } from 'next';
import Link from 'next/link';
import { Icon } from '@/components/icon';
import { Empty, Info, PageHead } from '@/components/states';
import { getInsurers } from '@/lib/api';
import { withParams } from '@/lib/query';

export const metadata: Metadata = { title: 'Insurance providers', description: 'Find hospitals and clinics in Nigeria that say they accept your health insurance.' };
export const dynamic = 'force-dynamic';

export default async function InsurancePage() {
  const insurers = await getInsurers();
  return (
    <div className="wrap">
      <PageHead title="Insurance providers" icon="shield" photo="family">
        Choose your insurer to see who says they accept it.
      </PageHead>
      {insurers.length === 0 ? (
        <Empty
          icon="shield"
          title="No insurer is listed yet"
          actions={
            <Link className="btn" href="/facilities">
              Search hospitals and clinics
            </Link>
          }
        >
          Hospitals add the insurance they accept to their own page. You can also ask when you call.
        </Empty>
      ) : (
        <>
          <ul className="services">
            {insurers.map((name) => (
              <li key={name}>
                <Link className="service-card" href={withParams('/facilities', { insurer: name }, {})} prefetch={false}>
                  <span className="mark violet">
                    <Icon name="shield" />
                  </span>
                  <strong>{name}</strong>
                  <span className="go">
                    See who accepts it
                    <Icon name="right" />
                  </span>
                </Link>
              </li>
            ))}
          </ul>
          <div style={{ marginTop: '1.5rem' }}>
            <Info>Facilities say which insurance they accept. Ask the facility, or your insurer, whether your own plan covers the visit.</Info>
          </div>
        </>
      )}
    </div>
  );
}
