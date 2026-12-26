import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { BookingState } from '@/app/facilities/[slug]/book/actions';
import type { LookupState } from '@/app/booking-status/actions';
import type { FacilityCard as Card } from '@/lib/types';

const sendBookingRequest = vi.fn<(prev: BookingState, fd: FormData) => Promise<BookingState>>();
const checkBookingStatus = vi.fn<(prev: LookupState, fd: FormData) => Promise<LookupState>>();
vi.mock('@/app/facilities/[slug]/book/actions', () => ({ sendBookingRequest: (p: BookingState, fd: FormData) => sendBookingRequest(p, fd) }));
vi.mock('@/app/booking-status/actions', () => ({ checkBookingStatus: (p: LookupState, fd: FormData) => checkBookingStatus(p, fd) }));

import { BookingForm } from './booking-form';
import { FacilityCard, ServiceLine } from './facility';
import { FacilityFilters, MainSearch } from './filters';
import { LookupForm } from './lookup-form';
import { Pagination } from './pagination';

const facility: Card = {
  slug: 'demo-main-hospital',
  display_name: 'DEMO Main Hospital',
  facility_type: 'hospital',
  summary: 'A demonstration hospital.',
  state: 'Lagos',
  lga: 'Ikeja',
  city: 'Ikeja',
  phone: '08030000001',
  emergency_services: true,
  insurers_accepted: ['DEMO Health Insurance'],
  verified: true,
  accepts_booking_requests: true, online_booking: false,
};

beforeEach(() => {
  sendBookingRequest.mockReset();
  checkBookingStatus.mockReset();
});

describe('the booking form', () => {
  const services = [
    { id: 's1', label: 'Full blood count (from ₦3,500)' },
    { id: 's2', label: 'Chest X-ray' },
  ];

  it('asks for what is needed, offers the services and doctors, and warns against medical details and emergencies', () => {
    render(<BookingForm slug="demo" services={services} providers={[{ id: 'p1', label: 'Dr Demo' }]} />);
    expect(screen.getByLabelText(/Your name/)).toBeRequired();
    expect(screen.getByLabelText(/Mobile number/)).toHaveAttribute('type', 'tel');
    expect(screen.getByLabelText(/Preferred date/)).toHaveAttribute('min');
    expect(screen.getByLabelText(/Preferred date/)).toHaveAttribute('max');
    expect(screen.getByRole('radio', { name: 'Any time' })).toBeChecked();
    expect(screen.getByRole('option', { name: 'Chest X-ray' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'Dr Demo' })).toBeInTheDocument();
    expect(screen.getByText(/Do not write medical details here/)).toBeInTheDocument();
    expect(screen.getByText(/not a confirmed appointment/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'privacy notice' })).toHaveAttribute('href', '/privacy');
  });

  it('preselects the service the visitor came from', () => {
    render(<BookingForm slug="demo" services={services} providers={[]} serviceId="s2" />);
    expect(screen.getByLabelText(/Service/)).toHaveValue('s2');
    expect(screen.queryByLabelText(/Doctor/)).not.toBeInTheDocument();
  });

  it('has a hidden field that people never reach, for catching programs', () => {
    render(<BookingForm slug="demo" services={[]} providers={[]} />);
    const trap = document.getElementById('company')!;
    expect(trap).toHaveAttribute('tabindex', '-1');
    expect(trap.closest('[aria-hidden="true"]')).not.toBeNull();
    expect(trap).toHaveAttribute('autocomplete', 'off');
  });

  it('sends the facility address as a hidden field and shows each error next to its field, keeping what was typed', async () => {
    sendBookingRequest.mockResolvedValue({ errors: { phone: 'Enter a Nigerian mobile number, for example 0803 123 4567.', consent: 'Please agree so the facility can contact you.' }, values: { name: 'Ada', phone: '123' } });
    render(<BookingForm slug="demo" services={[]} providers={[]} />);
    await userEvent.type(screen.getByLabelText(/Your name/), 'Ada');
    await userEvent.click(screen.getByRole('button', { name: 'Send request' }));
    expect(await screen.findByText('Enter a Nigerian mobile number, for example 0803 123 4567.')).toBeInTheDocument();
    expect(screen.getByText('Please agree so the facility can contact you.')).toBeInTheDocument();
    expect(screen.getByText('Please fix the highlighted fields.')).toBeInTheDocument();
    expect(screen.getByLabelText(/Your name/)).toHaveValue('Ada');
    expect(screen.getByLabelText(/Mobile number/)).toHaveAttribute('aria-invalid', 'true');
    const fd = sendBookingRequest.mock.calls[0]![1];
    expect(fd.get('slug')).toBe('demo');
    expect(fd.get('name')).toBe('Ada');
  });

  it('shows a general problem from the server in an alert', async () => {
    sendBookingRequest.mockResolvedValue({ message: 'This facility cannot take more online requests today. Please call them.' });
    render(<BookingForm slug="demo" services={[]} providers={[]} />);
    await userEvent.click(screen.getByRole('button', { name: 'Send request' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('cannot take more online requests today');
  });
});

describe('checking a request', () => {
  it('explains each status in plain words, with the facility and the day asked for', async () => {
    checkBookingStatus.mockResolvedValue({ result: { reference: 'BK-1', status: 'confirmed', preferred_date: '2027-03-02', confirmed_for: '2027-03-02T09:00:00Z', facility: 'DEMO Main Hospital', message: null } });
    render(<LookupForm />);
    await userEvent.click(screen.getByRole('button', { name: 'Check' }));
    expect(await screen.findByText('The facility offered a time')).toBeInTheDocument();
    expect(screen.getByText('DEMO Main Hospital')).toBeInTheDocument();
    expect(screen.getByText(/2 March 2027/)).toBeInTheDocument();
    expect(screen.getByText('Time offered')).toBeInTheDocument();
  });

  it('shows the facility\'s message when a request was declined', async () => {
    checkBookingStatus.mockResolvedValue({ result: { reference: 'BK-1', status: 'declined', preferred_date: '2027-03-02', confirmed_for: null, facility: 'X', message: 'We are closed that week.' } });
    render(<LookupForm />);
    await userEvent.click(screen.getByRole('button', { name: 'Check' }));
    expect(await screen.findByText('We are closed that week.')).toBeInTheDocument();
    expect(screen.getByText('The facility could not offer this')).toBeInTheDocument();
  });

  it('does not say which of the reference or the number was wrong', async () => {
    checkBookingStatus.mockResolvedValue({ notFound: true });
    render(<LookupForm />);
    await userEvent.click(screen.getByRole('button', { name: 'Check' }));
    expect(await screen.findByText(/No request matches that reference and number/)).toBeInTheDocument();
    expect(screen.getByText(/cannot say which one is wrong/)).toBeInTheDocument();
  });

  it('shows field mistakes next to the fields', async () => {
    checkBookingStatus.mockResolvedValue({ errors: { reference: 'Enter the reference you were given, for example BK-AB12CD34.', phone: 'Enter the mobile number you gave when you asked, for example 0803 123 4567.' }, values: { reference: 'x' } });
    render(<LookupForm />);
    await userEvent.click(screen.getByRole('button', { name: 'Check' }));
    expect(await screen.findByText(/for example BK-AB12CD34/)).toBeInTheDocument();
    expect(screen.getByLabelText(/Reference/)).toHaveValue('x');
  });
});

describe('facility cards', () => {
  it('shows the kind, the verified and emergency marks, and both actions', () => {
    render(<ul><FacilityCard f={facility} /></ul>);
    expect(screen.getByRole('link', { name: 'DEMO Main Hospital' })).toHaveAttribute('href', '/facilities/demo-main-hospital');
    expect(screen.getByText('Hospital')).toBeInTheDocument();
    expect(screen.getByText('Verified listing')).toBeInTheDocument();
    expect(screen.getByText('Emergency services')).toBeInTheDocument();
    expect(screen.getByText('Insurance: DEMO Health Insurance')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Request a booking' })).toHaveAttribute('href', '/facilities/demo-main-hospital/book');
  });

  it('offers a call instead of a request when the facility is not taking requests, and shows no verified mark when unverified', () => {
    render(<ul><FacilityCard f={{ ...facility, accepts_booking_requests: false, verified: false, emergency_services: false }} /></ul>);
    expect(screen.queryByRole('link', { name: 'Request a booking' })).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Call 0803 000 0001' })).toHaveAttribute('href', 'tel:08030000001');
    expect(screen.queryByText('Verified listing')).not.toBeInTheDocument();
    expect(screen.queryByText('Emergency services')).not.toBeInTheDocument();
  });

  it('a service shows its price from, preparation, turnaround and a request link only when bookable', () => {
    const s = { id: 's1', name: 'Full blood count', category: 'laboratory', description: 'A common blood test.', price_from_minor: 350000, currency: 'NGN' as const, prep_instructions: 'No fasting needed.', turnaround_hours: 24 };
    const { rerender } = render(<ServiceLine s={s} slug="demo" bookable />);
    expect(screen.getByText('from ₦3,500')).toBeInTheDocument();
    expect(screen.getByText(/No fasting needed/)).toBeInTheDocument();
    expect(screen.getByText(/Results in about 1 day/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Request this' })).toHaveAttribute('href', '/facilities/demo/book?service=s1');
    rerender(<ServiceLine s={s} slug="demo" bookable={false} />);
    expect(screen.queryByRole('link', { name: 'Request this' })).not.toBeInTheDocument();
  });
});

describe('pagination', () => {
  const href = (p: number) => `/facilities?page=${p}`;

  it('shows nothing for a single page', () => {
    const { container } = render(<Pagination page={1} total={8} perPage={10} pageHref={href} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('marks the current page, links the others, and skips the middle of a long list', () => {
    render(<Pagination page={5} total={200} perPage={10} pageHref={href} />);
    const nav = screen.getByRole('navigation', { name: 'Pages of results' });
    expect(within(nav).getByText('5').closest('[aria-current="page"]')).not.toBeNull();
    expect(within(nav).getByRole('link', { name: 'Previous' })).toHaveAttribute('href', '/facilities?page=4');
    expect(within(nav).getByRole('link', { name: 'Next' })).toHaveAttribute('href', '/facilities?page=6');
    expect(within(nav).getByRole('link', { name: /Page ?1$/ })).toHaveAttribute('href', '/facilities?page=1');
    expect(within(nav).getByRole('link', { name: /Page ?20$/ })).toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: /Page ?10$/ })).not.toBeInTheDocument();
  });

  it('has no Previous on the first page and no Next on the last', () => {
    const { rerender } = render(<Pagination page={1} total={30} perPage={10} pageHref={href} />);
    expect(screen.queryByRole('link', { name: 'Previous' })).not.toBeInTheDocument();
    rerender(<Pagination page={3} total={30} perPage={10} pageHref={href} />);
    expect(screen.queryByRole('link', { name: 'Next' })).not.toBeInTheDocument();
  });
});

describe('a mistake in the booking request', () => {
  it('does not lose the service and doctor that were chosen', async () => {
    const services = [{ id: 's1', label: 'Full blood count' }, { id: 's2', label: 'Chest X-ray' }];
    const values = { name: '', phone: '08031234567', service_id: 's2', provider_id: 'p1' };
    sendBookingRequest.mockResolvedValueOnce({ errors: { name: 'Enter your name.' }, values } as BookingState);
    render(<BookingForm slug="demo" services={services} providers={[{ id: 'p1', label: 'Dr Demo' }]} />);
    await userEvent.selectOptions(screen.getByLabelText(/^Service/), 's2');
    await userEvent.selectOptions(screen.getByLabelText(/^Doctor/), 'p1');
    await userEvent.click(screen.getByRole('button', { name: /send/i }));
    await screen.findByText('Enter your name.');
    expect(screen.getByLabelText(/^Service/)).toHaveValue('s2');
    expect(screen.getByLabelText(/^Doctor/)).toHaveValue('p1');
  });
});

describe('the search filters', () => {
  const meta = { country: 'NG' as const, currency: 'NGN' as const, states: ['Abia', 'Lagos'], facility_types: ['hospital', 'pharmacy'], service_categories: ['laboratory'], privacy_notice_version: 'v1' };

  it('is a plain GET form (it works without JavaScript) that keeps the current choices', () => {
    render(
      <>
        <MainSearch label="Name, service or area" placeholder="Maternity, Ikeja" value="maternity" states={meta.states} state="Lagos" count={2} />
        <FacilityFilters meta={meta} values={{ q: 'maternity', state: 'Lagos', type: 'hospital', emergency: true }} />
      </>,
    );
    const form = screen.getByRole<HTMLFormElement>('form', { name: 'Filter hospitals and clinics' });
    expect(form).toHaveAttribute('method', 'get');
    expect(form).toHaveAttribute('action', '/facilities');
    expect(screen.getByRole('searchbox', { name: 'Name, service or area' })).toHaveValue('maternity');
    expect(screen.getByLabelText('State')).toHaveValue('Lagos');
    // The search at the top of the page sits outside the form but is sent with it.
    expect(Object.fromEntries(new FormData(form))).toMatchObject({ q: 'maternity', state: 'Lagos', type: 'hospital' });
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Search' }).form).toBe(form);
    expect(screen.getByLabelText('Kind of facility')).toHaveValue('hospital');
    expect(screen.getByLabelText(/emergency services/)).toBeChecked();
    expect(screen.getByLabelText(/Verified listings only/)).not.toBeChecked();
    expect(screen.getByRole('option', { name: 'Laboratory tests' })).toBeInTheDocument();
  });
});
