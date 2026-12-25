import { linkDoctor, setOnlineBooking, setOnlinePrice } from '@/app/actions';
import { ActionForm } from '@/components/action-form';
import { Badge, Card, Empty, Problem, safely } from '@/components/ui';
import { call, segment } from '@/lib/api';
import { requireViewer } from '@/lib/auth';

export const metadata = { title: 'Online booking' };

interface Facility { id: string; name: string }
interface Listing {
  id: string;
  status: string;
  online_booking: boolean;
  takes_online_payment: boolean;
  services: { id: string; name: string; is_active: boolean; online_price_minor: number | null }[];
  providers: { id: string; full_name: string; title: string | null; is_active: boolean; membership_id: string | null }[];
  scheduled_staff: { membership_id: string; name: string }[];
}

export default async function OnlineBookingPage() {
  const v = await requireViewer();
  const loaded = await safely(async () => {
    const facilities = (await call<{ data: Facility[] }>('GET', 'facilities', { token: v.token })).data;
    return Promise.all(facilities.map(async (f) => ({ facility: f, listing: (await call<{ data: Listing | null }>('GET', `facilities/${segment(f.id)}/marketplace-profile`, { token: v.token })).data })));
  });
  return (
    <>
      <h1>Online booking</h1>
      <p className="lead">Lets patients with a Salora account pick one of your doctors&rsquo; free times. You confirm each booking. The times come from your doctors&rsquo; schedules, so only what is free there can be booked.</p>
      {!loaded.ok ? <Problem error={loaded.error} /> : loaded.data.length === 0 ? <Empty>No facilities.</Empty> : loaded.data.map(({ facility, listing: l }) => (
        <Card key={facility.id} title={facility.name} actions={l ? <Badge status={l.online_booking ? 'active' : 'off'} /> : undefined}>
          {!l ? <Empty>This facility has no marketplace listing yet.</Empty> : (
            <>
              {l.status !== 'published' && <p>The listing is not public yet, so nobody can book.</p>}
              {l.scheduled_staff.length === 0 && <p>No doctor has a schedule here yet, so there are no times to offer.</p>}
              <ActionForm action={setOnlineBooking} submit={l.online_booking ? 'Stop online booking' : 'Let patients book online'} danger={l.online_booking} inline>
                <input type="hidden" name="id" value={l.id} />{!l.online_booking && <input type="hidden" name="online_booking" value="1" />}
              </ActionForm>
              <h3>Prices paid when booking</h3>
              <p>{l.takes_online_payment ? 'Give an exact price to have people pay before you see the booking. The money goes to your own account. Leave it empty and they pay at the hospital.' : 'Online payment is not set up for this facility, so people pay at the hospital whatever you enter here. The platform team connects your payment account.'}</p>
              {l.services.filter((s) => s.is_active).map((s) => (
                <ActionForm key={s.id} action={setOnlinePrice} submit="Save" inline>
                  <input type="hidden" name="id" value={l.id} /><input type="hidden" name="service_id" value={s.id} />
                  <label className="field"><span>{s.name} (naira)</span><input name="price_naira" inputMode="decimal" autoComplete="off" defaultValue={s.online_price_minor === null ? '' : s.online_price_minor / 100} /></label>
                </ActionForm>
              ))}
              <h3>Doctors&rsquo; names</h3>
              <p>A time shows the doctor&rsquo;s name only if they agreed to be listed and are linked here.</p>
              {l.providers.filter((d) => d.is_active).length === 0 && <Empty>No doctors are listed.</Empty>}
              {l.providers.filter((d) => d.is_active).map((d) => (
                <ActionForm key={d.id} action={linkDoctor} submit="Save" inline>
                  <input type="hidden" name="id" value={l.id} /><input type="hidden" name="provider_id" value={d.id} />
                  <label className="field">
                    <span>{d.title} {d.full_name}</span>
                    <select name="membership_id" defaultValue={d.membership_id ?? ''}>
                      <option value="">Not linked to a schedule</option>
                      {l.scheduled_staff.map((m) => <option key={m.membership_id} value={m.membership_id}>{m.name}</option>)}
                    </select>
                  </label>
                </ActionForm>
              ))}
            </>
          )}
        </Card>
      ))}
    </>
  );
}
