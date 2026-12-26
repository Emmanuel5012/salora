import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { ServiceCard } from '@/components/hits';
import { Icon, type IconName } from '@/components/icon';
import { Problem } from '@/components/problem';
import { Empty, PageHead } from '@/components/states';
import { searchServices } from '@/lib/api';
import { visitorIp } from '@/lib/server';
import type { PhotoName } from '@/lib/photos';
import type { Paged, ServiceHit } from '@/lib/types';

/**
 * Kinds of care that have no booking of their own on Salora yet. Each page says so plainly and shows the services that hospitals themselves list
 * under that name, so nothing here is a promise the site cannot keep.
 */
const CARE: Record<string, { title: string; icon: IconName; photo: PhotoName; term: string; intro: string; truth: string; other: [string, string] }> = {
  ambulance: {
    title: 'Ambulance services',
    icon: 'ambulance',
    photo: 'ambulance',
    term: 'ambulance',
    intro: 'Hospitals and services that list an ambulance.',
    truth: 'Salora cannot send an ambulance or tell you where one is. In an emergency call 112, or go to the nearest emergency department.',
    other: ['/facilities?emergency=1', 'Hospitals with emergency services'],
  },
  'home-care': {
    title: 'Home healthcare',
    icon: 'home',
    photo: 'home-care',
    term: 'home',
    intro: 'Nursing, tests and other care that a facility offers at your home.',
    truth: 'You book home care by asking the facility, like any other visit. Agree the address, time and price with them before anyone comes.',
    other: ['/facilities?bookable=1', 'Facilities you can book here'],
  },
  telemedicine: {
    title: 'Telemedicine',
    icon: 'video',
    photo: 'telemedicine',
    term: 'tele',
    intro: 'Care by phone or video that a facility offers.',
    truth: 'Salora does not have its own video visits yet. The facility tells you how it will call you.',
    other: ['/doctors', 'Find a doctor to visit'],
  },
  packages: {
    title: 'Health packages',
    icon: 'clipboard',
    photo: 'check-up',
    term: 'package',
    intro: 'Check-ups and bundles of tests offered at one price.',
    truth: 'Ask the facility exactly what a package includes before you pay for it.',
    other: ['/services?category=laboratory', 'Single laboratory tests'],
  },
};

type Props = { params: Promise<{ kind: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const c = CARE[(await params).kind];
  return c ? { title: c.title, description: `${c.intro} Across Nigeria.` } : { title: 'Not found' };
}

export default async function CarePage({ params }: Props) {
  const { kind } = await params;
  const c = Object.hasOwn(CARE, kind) ? CARE[kind]! : notFound();
  let found: Paged<ServiceHit> | null = null;
  let error: unknown = null;
  try {
    found = await searchServices({ q: c.term, per_page: 20 }, await visitorIp());
  } catch (e) {
    error = e;
  }
  const other = (
    <Link className="btn secondary" href={c.other[0]}>
      {c.other[1]}
    </Link>
  );
  return (
    <div className="wrap">
      <PageHead title={c.title} icon={c.icon} photo={c.photo}>
        {c.intro}
      </PageHead>
      {kind === 'ambulance' ? (
        <div className="problem" role="note">
          <p>{c.truth}</p>
          <a className="btn danger" href="tel:112">
            <Icon name="phone" />
            Call 112
          </a>
        </div>
      ) : (
        <p className="notice" role="note">
          {c.truth}
        </p>
      )}
      {error ? <Problem error={error} /> : null}
      {found?.data.length === 0 && (
        <Empty icon={c.icon} title="No facility lists this yet" actions={other}>
          When a hospital, clinic or laboratory adds it to its page, it appears here.
        </Empty>
      )}
      {found && found.data.length > 0 && (
        <>
          <ul className="cards">
            {found.data.map((h) => (
              <ServiceCard key={h.service.id} h={h} />
            ))}
          </ul>
          <div className="actions">{other}</div>
        </>
      )}
    </div>
  );
}
