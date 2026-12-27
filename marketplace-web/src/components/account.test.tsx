import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { describe, expect, it, vi } from 'vitest';
import type { FormState } from '@/lib/account';

const answer = vi.fn(async (): Promise<FormState> => ({}));
vi.mock('@/app/account/actions', () => Object.fromEntries(['registerAccount', 'signInAccount', 'signOutAccount', 'bookTime', 'cancelMyBooking', 'checkMyPayment', 'payForBooking', 'newConnectCode', 'saveMyPhone', 'changeMyPassword', 'closeMyAccount'].map((n) => [n, () => answer()])));

import { readFileSync } from 'node:fs';
import { byDay, latestBirthDate, partOfDay, prescriptionStatus, visitStatus } from '@/lib/account';
import type { Bill, LabResult, Prescription, Slot, Visit } from '@/lib/patient-types';
import { AccountPage, BillCard, LabCard, Nothing, PaymentLine, PrescriptionCard, VisitCard } from './account';
import { CloseForm, ConnectCode, PasswordForm, PhoneForm, RegisterForm, SignInForm } from './account-forms';
import { TimeForm } from './time-form';

async function violations(container: HTMLElement) {
  const result = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
  return result.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`);
}

const visit: Visit = { kind: 'booking', reference: 'BK-AB12CD34', status: 'new', starts_at: '2027-03-02T08:00:00+00:00', ends_at: '2027-03-02T08:30:00+00:00', hospital: { name: 'DEMO Main Hospital', slug: 'demo', phone: '08030000001', address: 'Ikeja' }, service: 'Consultation', doctor: 'Dr Demo', message: null, can_cancel: true, payment: { amount_minor: 500000, currency: 'NGN', pay_before: null, status: 'refund_due' }, created_at: '2027-03-01T08:00:00+00:00' };
const bill: Bill = { number: 'INV-1', hospital: 'DEMO', date: '2027-01-01T10:00:00+00:00', currency: 'NGN', total_minor: 300000, credited_minor: 0, insurer_minor: 100000, paid_minor: 50000, balance_minor: 150000, items: [{ description: 'Dressing', quantity: 2, total_minor: 300000 }], payments: [{ receipt: 'RC-1', method: 'cash', amount_minor: 50000, date: null }] };
const lab: LabResult = { number: 'LR-1', test: 'Haemoglobin', hospital: 'DEMO', requested_at: '2027-01-01T10:00:00+00:00', released_at: '2027-01-02T10:00:00+00:00', message: 'Please come and see me.', results: [{ name: 'Haemoglobin', value: '11.2', unit: 'g/dL', usual_range: '13 - 17', outside_range: true }, { name: 'Other', value: '5', unit: null, usual_range: null, outside_range: false }], culture: null };
const rx: Prescription = { number: 'RX-1', status: 'cancelled', hospital: 'DEMO', prescribed_by: 'Dr Demo', date: '2027-01-01T10:00:00+00:00', valid_until: null, items: [{ medicine: 'Amoxicillin', dose: '500 mg', route: 'oral', frequency: 'three times a day', duration_days: 5, quantity: null, instructions: null }, { medicine: 'Aspirin', dose: '75 mg', route: 'oral', frequency: 'once a day', duration_days: 30, quantity: null, instructions: null, stopped_at: '2027-01-03T10:00:00+00:00' }] };
const slots: Slot[] = ['2027-03-01T23:30:00+00:00', '2027-03-02T08:00:00+00:00', '2027-03-03T08:00:00+00:00'].map((s, i) => ({ id: `slot${i}`, starts_at: s, ends_at: s, doctor: i ? null : 'Dr Demo', specialty: null }));

describe('patient account screens', () => {
  it('have no structural accessibility problems', async () => {
    const { container } = render(
      <div>
        <RegisterForm next="/account" />
        <ConnectCode />
      </div>,
    );
    expect(await violations(container)).toEqual([]);
    const lists = render(
      <AccountPage title="Records" here="/account">
        <h2>Coming up</h2>
        <ul>
          <VisitCard v={visit} />
          <BillCard b={bill} />
          <LabCard r={lab} />
          <PrescriptionCard p={rx} />
        </ul>
        <TimeForm slug="demo" hospital="DEMO" dayLabel="Tuesday" slots={slots} services={[{ id: 's', label: 'Consultation' }]} payable />
      </AccountPage>,
    );
    expect(await violations(lists.container)).toEqual([]);
    for (const form of [<SignInForm key="a" next="/account" />, <PasswordForm key="b" email="a@b.co" />, <PhoneForm key="c" phone="08031234567" />, <CloseForm key="d" />]) {
      const r = render(form);
      expect(await violations(r.container)).toEqual([]);
      r.unmount();
    }
  }, 30_000); // the accessibility checker is slow on a busy machine

  it('groups times by the part of the day in Nigeria, whatever the clock of the computer', () => {
    expect(['2027-03-01T23:30:00Z', '2027-03-02T10:59:00Z', '2027-03-02T11:00:00Z', '2027-03-02T15:59:00Z', '2027-03-02T16:00:00Z'].map(partOfDay)).toEqual(['Morning', 'Morning', 'Afternoon', 'Afternoon', 'Evening']);
  });

  it('sums up the booking as it is made, and a mistake loses nothing', async () => {
    const services = [{ id: 's', label: 'Consultation (₦5,000, pay online)', name: 'Consultation', pay: '₦5,000, on the next page' }];
    render(<TimeForm slug="demo" hospital="DEMO" dayLabel="Tuesday" slots={slots} services={services} payable />);
    const summary = within(screen.getByRole('group', { name: 'Your booking' }));
    expect(summary.getByText('Choose a time')).toBeInTheDocument();
    const lines = () => summary.getAllByRole('term').map((t) => t.textContent);
    const before = lines();
    await userEvent.click(screen.getAllByRole('radio', { name: /^9:00/ })[0]!);
    await userEvent.selectOptions(screen.getByLabelText('What is the visit for?'), 's');
    for (const text of ['9:00', 'Consultation', '₦5,000, on the next page', 'The hospital decides']) expect(summary.getByText(text)).toBeInTheDocument();
    expect(lines()).toEqual(before); // nothing appears or goes, so the button never moves under a finger
    answer.mockResolvedValueOnce({ errors: { consent: 'Please agree.' }, values: { slot_id: 'slot1', service_id: 's' } });
    await userEvent.click(screen.getByRole('button', { name: 'Book this time' }));
    await screen.findByText('Please agree.');
    expect(screen.getByLabelText('What is the visit for?')).toHaveValue('s');
    expect(screen.getAllByRole('radio', { name: /^9:00/ })[0]!).toBeChecked();
  });

  it('moves to the first wrong field after a mistake, and the password can be shown', async () => {
    answer.mockResolvedValueOnce({ errors: { password: 'Enter your password.' }, values: { email: 'a@b.co' } });
    render(<SignInForm next="/account" />);
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));
    const box = await screen.findByLabelText('Password');
    await vi.waitFor(() => expect(box).toHaveFocus());
    expect(box).toHaveAccessibleDescription('Enter your password.');
    expect(box).toHaveAttribute('autocomplete', 'current-password');
    await userEvent.click(screen.getByRole('button', { name: 'Show: Password' }));
    expect(box).toHaveAttribute('type', 'text');
  });

  it('says why a list is empty', () => {
    const { rerender } = render(<Nothing meta={{ hospitals: [], limit: 100 }} what="bills" />);
    expect(screen.getByText(/No hospital is connected yet/)).toBeInTheDocument();
    rerender(<Nothing meta={{ hospitals: [{ name: 'Grace Hospital', connected_at: '' }], limit: 100 }} what="bills" />);
    expect(screen.getByText(/Grace Hospital has no bills/)).toBeInTheDocument();
  });

  it('shows what is owed, what is outside the usual range in words, a cancelled prescription, and money owed back', () => {
    render(
      <ul>
        <BillCard b={bill} />
        <LabCard r={lab} />
        <PrescriptionCard p={rx} />
        <li>
          <PaymentLine v={visit} />
        </li>
      </ul>,
    );
    expect(screen.getByText('₦1,500 left to pay')).toBeInTheDocument();
    expect(screen.getAllByText('Outside the usual range')).toHaveLength(1);
    expect(screen.getByText(/do not use/)).toBeInTheDocument();
    expect(screen.getAllByText(/^Stopped on .*3.*2027: do not take it any more$/)).toHaveLength(1);
    expect(screen.getByText(/owes you this money back/)).toBeInTheDocument();
  });
});

describe('days and words', () => {
  it('groups times by the day in Nigeria, not by the UTC day', () => {
    expect([...byDay(slots)].map(([d, l]) => [d, l.length])).toEqual([['2027-03-02', 2], ['2027-03-03', 1]]);
  });
  it('knows the youngest birth date allowed and has words for statuses it has not seen', () => {
    expect(latestBirthDate(new Date('2026-12-31T23:30:00Z'))).toBe('2009-01-01');
    expect(visitStatus('on_hold').label).toBe('On hold');
    expect(prescriptionStatus('on_hold').label).toBe('On hold');
  });
  it('says what became of a prescription as the patient app does', () => {
    const app = readFileSync('../frontend/apps/patient_app/lib/words.dart', 'utf8');
    for (const s of ['issued', 'verified', 'completed', 'rejected', 'expired', 'cancelled']) expect(app).toContain(`'${s}' => ('${prescriptionStatus(s).label}'`);
  });
});
