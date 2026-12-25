import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { requestSteps, visitSteps } from '@/lib/account';
import { hoursToday, todayKey } from '@/lib/format';
import { parse } from '@/lib/saved';
import { kindHref, toSuggestions, type RawSuggestions, type Suggestion } from '@/lib/search';
import type { FacilityCard as Card } from '@/lib/types';

const push = vi.fn();
vi.mock('next/navigation', () => ({ useRouter: () => ({ push }), usePathname: () => '/doctors' }));

import { SiteHeader } from './chrome';
import { DoctorCard, FacilityCard } from './facility';
import { Applied } from './filters';
import { initials } from './icon';
import { PageFeedback } from './page-feedback';
import { SavedList } from './saved-list';
import { SearchBox } from './search-box';
import { StepsLine } from './steps-line';

const raw: RawSuggestions = {
  facilities: [{ slug: 'grace', name: 'Grace Hospital', facility_type: 'hospital', city: 'Ikeja', state: 'Lagos', verified: true }],
  doctors: [{ name: 'Ada Obi', title: 'Dr', specialty: 'Cardiology', facility: 'Grace Hospital', slug: 'grace' }],
  specialties: ['Cardiology'],
  services: [{ name: 'Blood count', category: 'laboratory' }],
  medicines: ['Paracetamol 500 mg'],
  locations: [{ city: null, state: 'Lagos' }, { city: 'Ikeja', state: 'Lagos' }],
};
const words = { type: (t: string) => t, category: (c: string) => c };
const facility: Card = { slug: 'grace', display_name: 'Grace Hospital', facility_type: 'hospital', summary: null, state: 'Lagos', lga: 'Ikeja', city: 'Ikeja', phone: null, emergency_services: false, insurers_accepted: [], verified: true, accepts_booking_requests: true, online_booking: false };

function answer(list: Suggestion[]) {
  const fetcher = vi.fn(async (_url: string, _init?: RequestInit) => Response.json({ suggestions: list }));
  vi.stubGlobal('fetch', fetcher);
  return fetcher;
}

beforeEach(() => {
  push.mockReset();
  act(() => {
    window.localStorage.clear();
    window.dispatchEvent(new Event('storage'));
  });
});

describe('where a search goes', () => {
  it('sends one kind to its own page and keeps what was typed', () => {
    expect(kindHref('doctors', 'heart', 'Lagos')).toBe('/doctors?q=heart&state=Lagos');
    expect(kindHref('pharmacy', undefined, 'Kano')).toBe('/facilities?state=Kano&type=pharmacy');
    expect(kindHref('tests', 'x-ray')).toBe('/services?q=x-ray');
    expect(kindHref('', 'x')).toBeNull();
    expect(kindHref('https://evil.example', 'x')).toBeNull();
  });

  it('turns every kind of match into a link to the page that shows it', () => {
    expect(toSuggestions(raw, 'Lagos', words).map((s) => s.href)).toEqual([
      '/facilities/grace',
      '/doctors?specialty=Cardiology&state=Lagos',
      '/doctors?q=Ada+Obi&state=Lagos',
      '/services?q=Blood+count&state=Lagos',
      '/medicines?q=Paracetamol+500+mg&state=Lagos',
      '/facilities?state=Lagos',
      '/facilities?state=Lagos&city=Ikeja',
    ]);
  });
});

describe('the search box', () => {
  it('is a plain form that works without suggestions', () => {
    render(<SearchBox states={['Kano', 'Lagos']} q="blood" state="Lagos" kind="tests" />);
    const form = screen.getByRole('search', { name: 'Search Salora' });
    expect(form).toHaveAttribute('method', 'get');
    expect(form).toHaveAttribute('action', '/search');
    expect(screen.getByLabelText('What are you looking for?')).toHaveValue('blood');
    expect(screen.getByLabelText('Location')).toHaveValue('Lagos');
    expect(screen.getByLabelText('Provider or service')).toHaveValue('tests');
  });

  it('suggests while typing, is worked with the keyboard, and opens what was chosen', async () => {
    const fetcher = answer(toSuggestions(raw, undefined, words));
    const { container } = render(<SearchBox states={['Lagos']} />);
    const box = screen.getByRole('combobox', { name: 'What are you looking for?' });
    await userEvent.type(box, 'gr');
    const list = await screen.findByRole('listbox', { name: 'Suggestions' });
    expect(await within(list).findByRole('option', { name: /^Grace Hospital/ })).toBeInTheDocument();
    expect(fetcher).toHaveBeenCalledTimes(1);                 // one question for the word, not one per letter
    expect(String(fetcher.mock.calls[0]![0])).toBe('/suggest?q=gr');
    expect(box).toHaveAttribute('aria-expanded', 'true');
    const found = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(found.violations.map((v) => v.id)).toEqual([]);

    await userEvent.keyboard('{ArrowDown}{ArrowDown}');
    const option = within(list).getByRole('option', { name: /^Cardiology/ });
    expect(option).toHaveAttribute('aria-selected', 'true');
    expect(box).toHaveAttribute('aria-activedescendant', option.id);
    await userEvent.keyboard('{Enter}');
    expect(push).toHaveBeenCalledWith('/doctors?specialty=Cardiology');
    expect(box).toHaveAttribute('aria-expanded', 'false');
  });

  it('closes on Escape, and Enter with nothing chosen is left to the form', async () => {
    answer(toSuggestions(raw, undefined, words));
    render(<SearchBox states={[]} />);
    const box = screen.getByRole('combobox', { name: 'What are you looking for?' });
    await userEvent.type(box, 'gra');
    await screen.findAllByRole('option');
    await userEvent.keyboard('{Escape}');
    expect(box).toHaveAttribute('aria-expanded', 'false');
    expect(fireEvent.keyDown(box, { key: 'Enter' })).toBe(true);
    expect(push).not.toHaveBeenCalled();
  });

  it('stays quiet when there is nothing to suggest or the answer fails', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => Promise.reject(new Error('offline'))));
    render(<SearchBox states={[]} />);
    const box = screen.getByRole('combobox', { name: 'What are you looking for?' });
    await userEvent.type(box, 'zz');
    await waitFor(() => expect(box).toHaveAttribute('aria-expanded', 'false'));
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });
});

describe('results say only what is known', () => {
  it('says when a listing has not been checked, and does not repeat its unchecked hours', () => {
    const hours = Object.fromEntries(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'].map((d) => [d, '08:00-17:00']));
    const { rerender } = render(<ul><FacilityCard f={{ ...facility, verified: false, opening_hours: hours }} /></ul>);
    expect(screen.getByText('Not verified yet')).toBeInTheDocument();
    expect(screen.queryByText(/Today/)).not.toBeInTheDocument();
    rerender(<ul><FacilityCard f={{ ...facility, opening_hours: hours, service_names: ['Blood count'], service_count: 6, consultation_from_minor: 500000 }} /></ul>);
    expect(screen.getByText('Today: 08:00-17:00')).toBeInTheDocument();
    expect(screen.getByText('and 5 more')).toBeInTheDocument();
    expect(screen.getByText('from ₦5,000')).toBeInTheDocument();
  });

  it('a doctor is shown with where they work and booked there by name', () => {
    render(<ul><DoctorCard doctor={{ id: 'd1', full_name: 'Ada Obi', title: 'Dr', specialty: 'Cardiology', bio: null, languages: ['English'], years_experience: 12, licence_body: null }} facility={{ ...facility, online_booking: false }} /></ul>);
    expect(screen.getByRole('link', { name: 'Dr Ada Obi' })).toHaveAttribute('href', '/facilities/grace/doctors/d1');
    expect(screen.getByRole('link', { name: 'Request a booking' })).toHaveAttribute('href', '/facilities/grace/book?provider=d1');
    expect(screen.getByText('(verified listing)')).toBeInTheDocument();
  });

  it('each filter in use can be taken off on its own', () => {
    render(<Applied base="/facilities" values={{ q: 'eye', state: 'Lagos', verified: true, emergency: false }} words={{ q: '“eye”', state: 'Lagos', verified: 'Verified', emergency: 'Emergency services' }} />);
    expect(screen.getAllByRole('link')).toHaveLength(3);
    expect(screen.getByRole('link', { name: /^Remove:\s*Lagos$/ })).toHaveAttribute('href', '/facilities?q=eye&verified=1');
  });

  it('uses the day it is in Nigeria', () => {
    const lateSunday = new Date('2026-12-27T23:30:00Z');       // already Monday in Lagos
    expect(todayKey(lateSunday)).toBe('mon');
    expect(hoursToday({ mon: '08:00-17:00' }, lateSunday)).toBe('08:00-17:00');
    expect(hoursToday(null)).toBeNull();
  });

  it('makes initials from names of any shape', () => {
    expect(['Grace Specialist Hospital', 'Ọlá Clinic', '(St) Mary', 'X', ''].map(initials)).toEqual(['GS', 'ỌC', 'M', 'X', '']);
  });
});

describe('saved places', () => {
  it('are kept in the browser, announced, listed and removed', async () => {
    render(
      <>
        <ul><FacilityCard f={facility} /></ul>
        <PageFeedback />
      </>,
    );
    const heart = screen.getByRole('button', { name: 'Save Grace Hospital' });
    expect(heart).toHaveAttribute('aria-pressed', 'false');
    await userEvent.click(heart);
    expect(heart).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('status')).toHaveTextContent('Saved on this device');
    expect(parse(window.localStorage.getItem('salora_saved'))).toEqual([{ slug: 'grace', name: 'Grace Hospital', type: 'hospital', city: 'Ikeja', state: 'Lagos' }]);

    const list = render(<SavedList />);
    expect(within(list.container).getByRole('link', { name: 'Grace Hospital' })).toHaveAttribute('href', '/facilities/grace');
    await userEvent.click(within(list.container).getByRole('button', { name: 'Save Grace Hospital' }));
    expect(within(list.container).getByText('Nothing saved yet')).toBeInTheDocument();
  });

  it('ignores anything in storage that is not a list of places', () => {
    for (const bad of [null, 'nonsense', '{}', '[1]', '[{"slug":"../x","name":"a","type":"b","city":"c","state":"d"}]']) expect(parse(bad)).toEqual([]);
  });
});

describe('progress of a booking', () => {
  const said = (steps: ReturnType<typeof visitSteps>) => steps.map((s) => `${s.label}:${s.state}`).join(' ');

  it('follows the booking and never shows later steps of one that stopped', () => {
    expect(said(visitSteps('unpaid', true))).toBe('Booked:done Paid:now Confirmed:todo Your visit:todo');
    expect(said(visitSteps('new', true))).toBe('Booked:done Paid:done Confirmed:now Your visit:todo');
    expect(said(visitSteps('requested', false))).toBe('Booked:done Confirmed:now Your visit:todo');
    expect(said(visitSteps('confirmed', false))).toBe('Booked:done Confirmed:done Your visit:now');
    expect(said(visitSteps('completed', false))).toBe('Booked:done Confirmed:done Your visit:done');
    expect(said(visitSteps('declined', true))).toBe('Booked:done Not going ahead:stopped');
    expect(said(requestSteps('new'))).toBe('Sent:done Facility answers:now Your visit:todo');
  });

  it('writes the state out for screen readers', () => {
    render(<StepsLine steps={visitSteps('confirmed', false)} />);
    expect(screen.getAllByRole('listitem').map((li) => li.textContent)).toEqual(['Booked (done)', 'Confirmed (done)', '3Your visit (now)']);
  });
});

describe('the header', () => {
  it('names every service and marks the current page', () => {
    render(<SiteHeader />);
    const nav = screen.getByRole('navigation', { name: 'Main' });
    for (const name of ['Hospitals and clinics', 'Find doctors', 'Medicines and pharmacies', 'Tests and diagnostics', 'Ambulance services', 'Home healthcare', 'Telemedicine', 'Check a request', 'My account'])
      expect(within(nav).getByRole('link', { name })).toBeInTheDocument();
    expect(within(nav).getByRole('link', { current: 'page' })).toHaveAccessibleName('Find doctors');
  });
});
