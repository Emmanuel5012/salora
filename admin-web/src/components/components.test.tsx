import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api';
import { ActionForm } from './action-form';
import { MenuLink } from './side-menu';
import { Badge, DnsInstructions, Filters, Problem, safely, Table } from './ui';

const at = vi.hoisted(() => ({ path: '/' }));
vi.mock('next/navigation', () => ({ usePathname: () => at.path, redirect: (to: string) => { throw new Error(`redirect:${to}`); } }));

describe('ActionForm', () => {
  it('shows the outcome and a secret once', async () => {
    const action = vi.fn(async () => ({ ok: true, message: 'New credential k2 created.', secret: { label: 'Client secret', value: 'sek-123', note: 'Shown once.' } }));
    render(<ActionForm action={action} submit="Create"><input type="hidden" name="id" value="x" /></ActionForm>);
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));
    expect(await screen.findByText('New credential k2 created.')).toBeInTheDocument();
    expect(screen.getByText('sek-123')).toBeInTheDocument();
    expect(screen.getByText(/cannot be shown again/)).toBeInTheDocument();
  });
  it('keeps showing the secret after the page makes the form unavailable', async () => {
    const action = vi.fn(async () => ({ ok: true, message: 'Created.', secret: { label: 'Client secret', value: 'sek-999' } }));
    const { rerender } = render(<ActionForm action={action} submit="Create" />);
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));
    expect(await screen.findByText('sek-999')).toBeInTheDocument();
    rerender(<ActionForm action={action} submit="Create" disabled disabledHint="Already waiting." />);
    expect(screen.getByText('sek-999')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Create' })).toBeDisabled();
    expect(screen.getByText('Already waiting.')).toBeInTheDocument();
  });
  it('announces a failure and field errors', async () => {
    const action = vi.fn(async () => ({ ok: false, message: 'Check the form.', fields: { hostname: 'Not a valid hostname.' } }));
    render(<ActionForm action={action} submit="Add" />);
    await userEvent.click(screen.getByRole('button', { name: 'Add' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Check the form.');
    expect(screen.getByText('Not a valid hostname.')).toBeInTheDocument();
  });
  it('asks with the browser\'s own question where there are no dialogs, and does not submit when it is declined', async () => {
    const action = vi.fn(async () => ({ ok: true, message: 'ok' }));
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    render(<ActionForm action={action} submit="Revoke" danger confirm="Sure?" />);
    await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
    expect(action).not.toHaveBeenCalled();
  });

  describe('asking first', () => {
    // jsdom has the element but cannot open it; this is the part of the browser's behaviour the form relies on.
    const proto = HTMLDialogElement.prototype;
    const before = proto.showModal;
    beforeEach(() => {
      proto.showModal = function () {
        this.setAttribute('open', '');
      };
    });
    afterEach(() => {
      proto.showModal = before;
    });
    /** Presses a button of the open dialog, as the browser would: the dialog closes with the button's value. */
    const answer = (name: string) => {
      const dialog = document.querySelector<HTMLDialogElement>('dialog[open]')!;
      const button = [...dialog.querySelectorAll('button')].find((b) => b.textContent === name)!;
      act(() => {
        dialog.removeAttribute('open');
        dialog.returnValue = button.value;
        dialog.dispatchEvent(new Event('close'));
      });
    };
    const revoke = (action: Parameters<typeof ActionForm>[0]['action'], children?: ReactNode) => render(<ActionForm action={action} submit="Revoke" danger confirm="Revoke this connection? It cannot be reinstated.">{children}</ActionForm>);

    it('names what is about to happen, with the safe answer first', async () => {
      const action = vi.fn(async () => ({ ok: true, message: 'Revoked.' }));
      revoke(action);
      await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
      const dialog = screen.getByRole('dialog', { name: 'Revoke this connection?' });
      expect(dialog).toHaveAccessibleDescription('It cannot be reinstated.');
      expect([...dialog.querySelectorAll('button')].map((b) => b.textContent)).toEqual(['Cancel', 'Revoke']);
      expect(action).not.toHaveBeenCalled();
    });
    it('does nothing when it is cancelled, asks again the next time, and goes ahead once it is confirmed', async () => {
      const action = vi.fn(async () => ({ ok: true, message: 'Revoked.' }));
      revoke(action, <input name="id" defaultValue="c1" />);
      await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
      answer('Cancel');
      expect(action).not.toHaveBeenCalled();
      await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
      expect(action).not.toHaveBeenCalled();
      answer('Revoke');
      expect(await screen.findByText('Revoked.')).toBeInTheDocument();
      expect(action).toHaveBeenCalledTimes(1);
      await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
      expect(action).toHaveBeenCalledTimes(1);
    });
    it('does not take a past yes for a new one when a field was missing', async () => {
      const action = vi.fn(async () => ({ ok: true, message: 'Revoked.' }));
      revoke(action, <input name="reason" aria-label="Reason" defaultValue="x" required />);
      await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
      await userEvent.clear(screen.getByLabelText('Reason'));
      answer('Revoke');
      expect(action).not.toHaveBeenCalled();
      await userEvent.type(screen.getByLabelText('Reason'), 'y');
      await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
      expect(document.querySelector('dialog[open]')).not.toBeNull();
      expect(action).not.toHaveBeenCalled();
    });
  });
});

describe('the menu', () => {
  it('marks the page that is open, and only that one', () => {
    at.path = '/platform/deployments';
    render(<><MenuLink href="/platform/domains" text="Domains" icon="globe" /><MenuLink href="/platform/deployments" text="Deployments" icon="server" /></>);
    expect(screen.getByRole('link', { name: 'Deployments' })).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('link', { name: 'Domains' })).not.toHaveAttribute('aria-current');
  });
});

describe('Filters', () => {
  it('says which one is in use', () => {
    render(<Filters links={[{ href: '/x', text: 'All', here: false }, { href: '/x?status=active', text: 'Active', here: true }]} />);
    expect(screen.getByRole('navigation', { name: 'Filter by status' })).toBeInTheDocument();
    expect(screen.getByRole('link', { current: 'page' })).toHaveTextContent('Active');
  });
});

describe('Table', () => {
  it('has a name, a heading for every row and column, and each heading ready for the small layout', () => {
    render(<Table name="Domains" heads={['Hostname', 'Status']}><tr><th scope="row">a.ng</th><td>Active</td></tr></Table>);
    const region = screen.getByRole('region', { name: 'Domains' });
    expect(region).toHaveAttribute('tabindex', '0');
    expect(screen.getAllByRole('columnheader').map((h) => h.textContent)).toEqual(['Hostname', 'Status']);
    expect(screen.getByRole('rowheader', { name: 'a.ng' })).toBeInTheDocument();
    expect(region.querySelector('table')!.style.getPropertyValue('--h2')).toBe('"Status"');
  });
});

describe('ui', () => {
  it('explains a refusal without technical detail', () => {
    render(<Problem error={new ApiError(403, 'forbidden', 'x')} />);
    expect(screen.getByRole('alert')).toHaveTextContent('You do not have permission to see this page.');
    render(<Problem error={new Error('stack trace here')} />);
    expect(screen.queryByText(/stack trace/)).toBeNull();
  });
  it('lays out DNS records and does not trust other shapes', () => {
    render(<DnsInstructions steps={[{ step: 'ownership', type: 'TXT', name: '_salora-verification.a.ng', value: 'salora-verify=abc', note: 'Proves you control it.' }]} />);
    expect(screen.getByText('_salora-verification.a.ng')).toBeInTheDocument();
    expect(screen.getByText('Ownership')).toBeInTheDocument();
    render(<DnsInstructions steps={'<script>x</script>'} />);
    expect(screen.getByText('No instructions are available.')).toBeInTheDocument();
  });
  it('words a status', () => {
    render(<Badge status="pending_review" />);
    expect(screen.getByText('Pending review')).toBeInTheDocument();
  });
  it('sends an expired session to the sign-in page but contains other failures', async () => {
    expect((await safely(async () => { throw new ApiError(500, 'unavailable', 'down'); })).ok).toBe(false);
    await expect(safely(async () => { throw new ApiError(401, 'x', 'no'); })).rejects.toThrow('redirect:/login');
  });
});
