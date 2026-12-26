'use server';

import { revalidatePath } from 'next/cache';
import { redirect } from 'next/navigation';
import { ApiError, call, segment } from '@/lib/api';
import { homePath, requireViewer } from '@/lib/auth';
import { when } from '@/lib/format';
import { type ActionResult, done, failure, text } from '@/lib/result';
import { clearSession, getPendingToken, getToken, setOrg, setPending, setSession } from '@/lib/session';
import type { DemoLoad, Me } from '@/lib/types';

interface TokenReply { data: { token: string; expires_at?: string; requires_mfa: boolean } }

// ---------------------------------------------------------------- signing in and out

export async function login(_prev: ActionResult | null, form: FormData): Promise<ActionResult> {
  const email = text(form, 'email');
  const password = String(form.get('password') ?? '');
  if (!email || !password) return { ok: false, message: 'Enter your email and password.' };
  let next: string;
  try {
    const r = (await call<TokenReply>('POST', 'auth/login', { body: { email, password, device_name: 'admin-portal' } })).data;
    if (r.requires_mfa) {
      await setPending(r.token);
      next = '/login/mfa';
    } else {
      await setSession(r.token, r.expires_at);
      const me = (await call<{ data: Me }>('GET', 'auth/me', { token: r.token })).data;
      next = homePath(me);
    }
  } catch (e) {
    // The API gives one answer for an unknown account and a wrong password; the portal does not add detail.
    return failure(e);
  }
  redirect(next);
}

export async function verifyMfa(_prev: ActionResult | null, form: FormData): Promise<ActionResult> {
  const pending = await getPendingToken();
  if (!pending) redirect('/login');
  const code = text(form, 'code');
  if (!code) return { ok: false, message: 'Enter the code from your authenticator app.' };
  let next: string;
  try {
    const r = (await call<TokenReply>('POST', 'auth/mfa/verify', { token: pending, body: { code, device_name: 'admin-portal' } })).data;
    await setSession(r.token, r.expires_at);
    next = homePath((await call<{ data: Me }>('GET', 'auth/me', { token: r.token })).data);
  } catch (e) {
    if (e instanceof ApiError && e.isUnauthorised) {
      await clearSession();
      redirect('/login');
    }
    return failure(e);
  }
  redirect(next);
}

export async function logout(): Promise<void> {
  const token = await getToken();
  if (token) await call('POST', 'auth/logout', { token }).catch(() => undefined);
  await clearSession();
  redirect('/login');
}

// ---------------------------------------------------------------- shared runner

/** Runs one change as the signed-in person. An expired session goes to sign-in; anything else becomes a message on the form. */
async function run(paths: string[], fn: (token: string) => Promise<ActionResult>): Promise<ActionResult> {
  const { token } = await requireViewer();
  let result: ActionResult;
  let expired = false;
  try {
    result = await fn(token);
  } catch (e) {
    if (e instanceof ApiError && e.isUnauthorised) expired = true;
    result = failure(e);
  }
  if (expired) {
    await clearSession();
    redirect('/login');
  }
  if (result.ok) for (const p of paths) revalidatePath(p);
  return result;
}

const HOSPITAL = ['/hospital/connection', '/hospital/deployment', '/hospital/bookings', '/hospital/refunds', '/hospital/online-booking'];
const PLATFORM = ['/platform/connections', '/platform/profiles', '/platform/domains', '/platform/deployments', '/platform/listings'];

// ---------------------------------------------------------------- organization switcher and booking inbox

/** Switches the organization a person with several memberships is working in. Only one they belong to is accepted. */
export async function switchOrganization(form: FormData): Promise<void> {
  const viewer = await requireViewer();
  const id = text(form, 'organization_id');
  if (viewer.me.memberships.some((m) => m.status === 'active' && m.organization_id === id)) await setOrg(id);
  redirect('/hospital/connection');
}

/** Answers an online booking request: confirm with the time on offer, or decline with a short note the requester can read. */
export async function decideBooking(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const id = segment(form.get('id'));
    const decision = text(form, 'decision');
    if (decision !== 'confirm' && decision !== 'decline') return { ok: false, message: 'Choose confirm or decline.' };
    const at = text(form, 'confirmed_for');
    const set = form.get('set_time') === '1';           // the person picked one of the hospital's own times, so there is no time to give
    if (decision === 'confirm' && !at && !set) return { ok: false, message: 'Give the date and time you are offering.' };
    await call('POST', `marketplace/booking-requests/${id}/decision`, { token, body: { decision, confirmed_for: decision === 'confirm' && !set ? new Date(at).toISOString() : undefined, note: text(form, 'note') || undefined } });
    return done(decision === 'confirm' ? 'Confirmed. The requester sees the time when they check their request.' : 'Declined.');
  });
}

/** Says which patient a confirmed booking is for (a suggested record, a patient number, or a new record), which creates the appointment. */
export async function attachBooking(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const id = segment(form.get('id'));
    const mrn = text(form, 'mrn');
    const isNew = form.get('register_new') === '1';
    if (!isNew && !mrn) return { ok: false, message: 'Enter the patient number.' };
    await call('POST', `marketplace/booking-requests/${id}/patient`, { token, body: isNew ? { register_new: true, confirm_not_duplicate: form.get('confirm_not_duplicate') === '1' } : { mrn } });
    return done('Appointment made.');
  });
}

export async function recordBookingRefund(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    await call('POST', `marketplace/booking-refunds/${segment(form.get('id'))}`, { token, body: { reference: text(form, 'reference') } });
    return done('Recorded as returned.');
  });
}

// ---------------------------------------------------------------- hospital: online booking settings

export async function setOnlineBooking(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const on = form.get('online_booking') === '1';
    await call('PUT', `marketplace-profiles/${segment(form.get('id'))}/online-booking`, { token, body: { online_booking: on } });
    return done(on ? 'Patients can now book your free times.' : 'Turned off. Bookings already made stay.');
  });
}

/** The exact price to pay when booking, in naira; empty means people pay at the hospital. */
export async function setOnlinePrice(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const raw = text(form, 'price_naira').replace(/,/g, '');
    const naira = Number(raw);
    if (raw && (!Number.isFinite(naira) || naira < 100)) return { ok: false, message: 'Enter a price of at least ₦100, or leave it empty.' };
    await call('PATCH', `marketplace-profiles/${segment(form.get('id'))}/services/${segment(form.get('service_id'))}`, { token, body: { online_price_minor: raw ? Math.round(naira * 100) : null } });
    return done(raw ? 'Price saved.' : 'People pay for this at the hospital.');
  });
}

export async function linkDoctor(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    await call('PATCH', `marketplace-profiles/${segment(form.get('id'))}/providers/${segment(form.get('provider_id'))}`, { token, body: { membership_id: text(form, 'membership_id') || null } });
    return done('Saved.');
  });
}

// ---------------------------------------------------------------- hospital: domains

const DOMAIN_ACTIONS = ['verify', 'primary', 'suspend', 'reinstate', 'retry'] as const;

export async function addDomain(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    await call('POST', 'domains', { token, body: { hostname: text(form, 'hostname'), purpose: text(form, 'purpose'), certificate_mode: text(form, 'certificate_mode') || undefined } });
    return done('Domain added. Follow the DNS instructions, then check it.');
  });
}

export async function domainAction(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const id = segment(form.get('id'));
    const action = text(form, 'action');
    if (action === 'remove') {
      await call('DELETE', `domains/${id}`, { token });
      return done('Domain removed.');
    }
    if (!(DOMAIN_ACTIONS as readonly string[]).includes(action)) return { ok: false, message: 'Unknown action.' };
    await call('POST', `domains/${id}/${action}`, { token, body: action === 'suspend' ? { reason: text(form, 'reason') } : undefined });
    return done(action === 'verify' ? 'Checked. See the status below.' : 'Done.');
  });
}

// ---------------------------------------------------------------- hospital: connection

export async function registerWebhook(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const r = await call<{ signing_secret: string | null; note: string | null }>('PUT', `integrations/connections/${segment(form.get('id'))}/webhook`, { token, body: { url: text(form, 'url') } });
    return done('Webhook saved.', r.signing_secret ? { label: 'Webhook signing secret', value: r.signing_secret, note: r.note ?? undefined } : undefined);
  });
}

export async function rotateWebhookSecret(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const r = await call<{ signing_secret: string; note: string }>('POST', `integrations/connections/${segment(form.get('id'))}/webhook/secret`, { token });
    return done('New signing secret created.', { label: 'Webhook signing secret', value: r.signing_secret, note: r.note });
  });
}

export async function rotateCredential(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    const r = await call<{ key_id: string; client_secret: string; note: string }>('POST', `integrations/connections/${segment(form.get('id'))}/credentials/rotate`, { token });
    return done(`New credential ${r.key_id} created.`, { label: 'Client secret', value: r.client_secret, note: r.note });
  });
}

export async function retireCredential(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    await call('POST', `integrations/connections/${segment(form.get('id'))}/credentials/${segment(form.get('key_id'))}/retire`, { token });
    return done('Credential retired.');
  });
}

export async function resolveConflict(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(HOSPITAL, async (token) => {
    await call('POST', `integrations/conflicts/${segment(form.get('id'))}/resolve`, { token, body: { resolution_note: text(form, 'note'), retry: form.get('retry') === '1' } });
    return done('Marked as resolved.');
  });
}

// ---------------------------------------------------------------- platform

export async function createConnection(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    const scopes = form.getAll('scopes').filter((s): s is string => typeof s === 'string');
    const r = await call<{ client_secret: string | null; note: string; data: { client_id: string } }>('POST', 'platform/integrations/connections', {
      token,
      body: { organization_id: text(form, 'organization_id'), transport: text(form, 'transport'), scopes, mtls_required: form.get('mtls_required') === '1' },
    });
    return done(`Connection ${r.data.client_id} created.`, r.client_secret ? { label: 'Client secret', value: r.client_secret, note: r.note } : undefined);
  });
}

export async function setScopes(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    await call('PUT', `platform/integrations/connections/${segment(form.get('id'))}/scopes`, { token, body: { scopes: form.getAll('scopes').filter((s): s is string => typeof s === 'string') } });
    return done('Permissions updated.');
  });
}

export async function connectionAction(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    const action = text(form, 'action');
    if (!['suspend', 'reinstate', 'revoke'].includes(action)) return { ok: false, message: 'Unknown action.' };
    await call('POST', `platform/integrations/connections/${segment(form.get('id'))}/${action}`, { token, body: action === 'suspend' ? { reason: text(form, 'reason') } : undefined });
    return done(action === 'suspend' ? 'Connection suspended.' : action === 'reinstate' ? 'Connection reinstated.' : 'Connection revoked.');
  });
}

export async function reviewProfile(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    const decision = text(form, 'decision');
    if (!['approve', 'reject', 'suspend'].includes(decision)) return { ok: false, message: 'Unknown decision.' };
    await call('POST', `platform/provider-profiles/${segment(form.get('id'))}/review`, { token, body: { decision, verified: form.get('verified') === '1', note: text(form, 'note') || undefined } });
    return done('Decision recorded.');
  });
}

export async function reviewListing(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    const action = text(form, 'action');
    if (!['approve', 'reject', 'suspend', 'reinstate'].includes(action)) return { ok: false, message: 'Unknown decision.' };
    await call('POST', `platform/marketplace/profiles/${segment(form.get('id'))}/review`, { token, body: { action, verified: action === 'approve' ? form.get('verified') === '1' : undefined, note: text(form, 'note') || undefined } });
    return done('Decision recorded.');
  });
}

/** The hospital's own account at the payment provider. Money paid with bookings goes there, so only the platform can change it. */
export async function setSettlementAccount(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    const account = text(form, 'settlement_account');
    await call('PUT', `platform/marketplace/profiles/${segment(form.get('id'))}/settlement-account`, { token, body: { settlement_account: account || null } });
    return done(account ? 'Account saved. Patients can pay this hospital online.' : 'Removed. Patients pay at the hospital.');
  });
}

export async function overrideEntitlements(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run([...PLATFORM, '/platform/packages'], async (token) => {
    const overrides: Record<string, unknown> = {};
    const maxDomains = text(form, 'max_domains');
    if (maxDomains) overrides.max_domains = Number.parseInt(maxDomains, 10);
    for (const k of ['max_facilities', 'max_users'] as const) {
      const raw = text(form, k);
      if (raw) overrides[k] = Number.parseInt(raw, 10);
    }
    const models = form.getAll('deployment_models').filter((m): m is string => typeof m === 'string');
    if (models.length) overrides.deployment_models = models;
    if (form.get('webhooks') === '1') overrides.webhooks = true;
    if (form.get('advanced_auth') === '1') overrides.advanced_auth = true;
    if (text(form, 'branding')) overrides.branding = text(form, 'branding');
    await call('PUT', `platform/organizations/${segment(form.get('organization_id'))}/entitlements`, { token, body: { overrides, reason: text(form, 'reason') } });
    return done(Object.keys(overrides).length ? 'Overrides saved.' : 'All overrides cleared: the organization follows its package again.');
  });
}

/** Sets a package's price (entered in naira, stored in kobo) and billing cycle; existing invoices keep the price they were issued at. */
export async function setPlanPrice(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(['/platform/packages'], async (token) => {
    const naira = Number(text(form, 'price_naira'));
    if (!Number.isFinite(naira) || naira < 0) return { ok: false, message: 'Enter the price in naira, 0 or more.' };
    await call('PATCH', `platform/plans/${segment(form.get('code'))}`, { token, body: { price_minor: Math.round(naira * 100), billing_interval: text(form, 'billing_interval') || undefined, reason: text(form, 'reason') } });
    return done('Price saved. It applies from the next billing period.');
  });
}

export async function invoiceAction(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(['/platform/packages'], async (token) => {
    const id = segment(form.get('id'));
    if (text(form, 'action') === 'void') {
      await call('POST', `platform/subscription-invoices/${id}/void`, { token, body: { reason: text(form, 'reason') } });
      return done('Invoice voided.');
    }
    await call('POST', `platform/subscription-invoices/${id}/paid`, { token, body: { reference: text(form, 'reference'), method: text(form, 'method') || 'bank_transfer' } });
    return done('Payment recorded.');
  });
}

/** Suspends or reactivates any organization, or gives a demo organization a fresh period (which also reactivates it). The API decides what is allowed; its wording is shown. */
export async function organizationAction(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(['/platform/organizations'], async (token) => {
    const id = segment(form.get('id'));
    const action = text(form, 'action');
    if (action === 'extend') {
      await call('POST', `platform/organizations/${id}/demo/extend`, { token });
      return done('Demo extended and active.');
    }
    if (action !== 'suspend' && action !== 'reactivate') return { ok: false, message: 'Unknown action.' };
    await call('PATCH', `platform/organizations/${id}/status`, { token, body: { status: action === 'suspend' ? 'suspended' : 'verified' } });
    return done(action === 'suspend' ? 'Organization suspended. Its people can no longer sign in to it.' : 'Organization reactivated.');
  });
}

/** The demo hospital: created if there is none, otherwise what is missing and a new day of work. It can take far longer than an ordinary call. */
export async function loadDemoAction(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(['/platform/organizations'], async (token) => {
    const { data: d } = await call<{ data: DemoLoad }>('POST', 'platform/demo/load', { token, body: { new_password: form.get('new_password') === '1' }, timeoutMs: 150_000 });
    const added = Object.entries(d.added).map(([what, n]) => `${n} ${n === 1 ? what.replace(/s$/, '') : what}`).join(', ');
    const message = [
      d.created ? `The demo hospital is ready, with ${added}.` : added ? `Added to the demo hospital: ${added}.` : 'Everything for today was already there.',
      ...d.not_loaded.map((p) => `Not loaded: ${p.part.toLowerCase()}. ${p.reason}`),
      `The demo runs until ${when(d.organization.demo_expires_at)}.`,
    ].join(' ');
    return done(message, d.password ? { label: 'Password for every demo account', value: d.password, note: 'Shown once.' } : undefined, d.accounts.map((a) => ({ label: a.role, value: a.email })));
  });
}

export async function platformDomainAction(_p: ActionResult | null, form: FormData): Promise<ActionResult> {
  return run(PLATFORM, async (token) => {
    const action = text(form, 'action');
    if (!['suspend', 'reinstate'].includes(action)) return { ok: false, message: 'Unknown action.' };
    await call('POST', `platform/domains/${segment(form.get('id'))}/${action}`, { token, body: action === 'suspend' ? { reason: text(form, 'reason') } : undefined });
    return done(action === 'suspend' ? 'Domain suspended.' : 'Domain reinstated.');
  });
}
