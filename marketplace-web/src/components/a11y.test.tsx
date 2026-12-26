import { render } from '@testing-library/react';
import axe from 'axe-core';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/app/facilities/[slug]/book/actions', () => ({ sendBookingRequest: async () => ({}) }));
vi.mock('@/app/booking-status/actions', () => ({ checkBookingStatus: async () => ({}) }));

import { BookingForm } from './booking-form';
import { SiteFooter, SiteHeader } from './chrome';
import { FacilityCard } from './facility';
import { FacilityFilters, MainSearch } from './filters';
import { LookupForm } from './lookup-form';
import { Pagination } from './pagination';

// Colour contrast needs a real browser; everything else axe can check structurally is checked here.
async function violations(container: HTMLElement) {
  const result = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
  return result.violations.map((v) => `${v.id}: ${v.help} (${v.nodes.map((n) => n.target.join(' ')).join(', ')})`);
}

const facility = { slug: 'demo', display_name: 'DEMO Main Hospital', facility_type: 'hospital', summary: 'A hospital.', state: 'Lagos', lga: null, city: 'Ikeja', phone: '08030000001', emergency_services: true, insurers_accepted: [], verified: true, accepts_booking_requests: true, online_booking: false };
const meta = { country: 'NG' as const, currency: 'NGN' as const, states: ['Lagos'], facility_types: ['hospital'], service_categories: ['laboratory'], privacy_notice_version: 'v1' };

describe('accessibility of the building blocks', () => {
  it('the booking form has labelled fields, grouped radios, and no structural problems', async () => {
    const { container } = render(<BookingForm slug="demo" services={[{ id: 's', label: 'Blood count' }]} providers={[{ id: 'p', label: 'Dr Demo' }]} />);
    expect(await violations(container)).toEqual([]);
  });

  it('the request lookup form', async () => {
    const { container } = render(<LookupForm />);
    expect(await violations(container)).toEqual([]);
  });

  it('the search filters, the result card and the pager', async () => {
    const { container } = render(
      <div>
        <MainSearch label="Name, service or area" placeholder="Maternity, Ikeja" states={meta.states} count={0} />
        <FacilityFilters meta={meta} values={{}} />
        <ul>
          <FacilityCard f={facility} />
        </ul>
        <Pagination page={2} total={50} perPage={10} pageHref={(p) => `/x?page=${p}`} />
      </div>,
    );
    expect(await violations(container)).toEqual([]);
  });

  it('the header and footer landmarks', async () => {
    const { container } = render(
      <div>
        <SiteHeader />
        <SiteFooter />
      </div>,
    );
    expect(await violations(container)).toEqual([]);
  });
});
