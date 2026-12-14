import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api';
import { ActionForm } from './action-form';
import { Badge, DnsInstructions, Problem, safely } from './ui';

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
  it('does not submit when a confirmation is declined', async () => {
    const action = vi.fn(async () => ({ ok: true, message: 'ok' }));
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    render(<ActionForm action={action} submit="Revoke" danger confirm="Sure?" />);
    await userEvent.click(screen.getByRole('button', { name: 'Revoke' }));
    expect(action).not.toHaveBeenCalled();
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
  it('lets an expired session through but contains other failures', async () => {
    expect((await safely(async () => { throw new ApiError(500, 'unavailable', 'down'); })).ok).toBe(false);
    await expect(safely(async () => { throw new ApiError(401, 'x', 'no'); })).rejects.toBeInstanceOf(ApiError);
  });
});
