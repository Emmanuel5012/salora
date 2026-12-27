<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\PatientPortal\Models\BookingPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\MakesPatientPortal;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class PatientBookingTest extends TestCase
{
    use MakesPatientPortal, MakesTenants, RefreshDatabase;

    private string $token;

    /** @var array<string, array{status: string, amount: int}> what the pretend provider says about each reference */
    private array $provider = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->setUpHospital();
        $this->token = $this->signUp();
    }

    private function slotStatus($slot): string
    {
        return DB::table('schedule_slots')->where('id', $slot->id)->value('status');
    }

    private function decide(string $ref, string $decision, array $extra = [])
    {
        return $this->staff($this->manager)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/decision', ['decision' => $decision] + $extra);
    }

    /** Paystack answered by a pretend server; nothing leaves this machine. */
    private function withPaystack(int $price = 500000): void
    {
        config(['salora.finance.gateway' => 'paystack', 'salora.finance.paystack_secret' => 'pretend-key', 'salora.patient_portal.site_url' => 'https://site.example.test']);
        $this->staff($this->platformUser('platform_admin'))->putJson("/api/v1/platform/marketplace/profiles/{$this->profile->id}/settlement-account", ['settlement_account' => 'ACCT_pretend'])->assertOk();
        DB::table('marketplace_services')->where('id', $this->serviceId)->update(['online_price_minor' => $price]);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/transaction/initialize')) {
                return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/'.$request['reference']]]);
            }
            $ref = basename($request->url());
            $said = $this->provider[$ref] ?? null;

            return $said ? Http::response(['status' => true, 'data' => ['id' => 7, 'reference' => $ref, 'currency' => 'NGN'] + $said]) : Http::response(['status' => false], 404);
        });
    }

    private function reference(string $bookingRef): string
    {
        return DB::table('booking_payments')->where('booking_request_id', $this->bookingId($bookingRef))->latest('id')->value('reference');
    }

    private function ledger(string $code): int
    {
        $r = DB::table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')->where('ledger_accounts.code', $code)->selectRaw('sum(credit_minor) - sum(debit_minor) as v')->value('v');

        return (int) $r;
    }

    // ------------------------------------------------------------ picking a time

    public function test_open_times_are_listed_without_internal_details_and_name_only_consenting_doctors(): void
    {
        $other = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->inTenant($this->org, fn () => (new MarketplaceProvider(['profile_id' => $this->profile->id, 'full_name' => 'Ada Obi', 'title' => 'Dr', 'specialty' => 'Cardiology', 'consent_recorded' => true, 'membership_id' => $this->membershipId($this->org, $this->doctor)]))->forceFill(['consent_recorded_at' => now()])->save());
        $a = $this->slot(48);
        $b = $this->slot(50, $other);
        $this->slot(0);                                                              // too soon
        $this->slot(24 * 90);                                                        // too far ahead
        DB::table('schedule_slots')->where('id', $this->slot(52)->id)->update(['status' => 'blocked']);

        $rows = $this->patient($this->token)->getJson('/api/v1/patient/facilities/grace-hospital/slots')->assertOk()->json('data');
        $this->assertSame([$a->id, $b->id], array_column($rows, 'id'));
        $this->assertSame(['Dr Ada Obi', null], array_column($rows, 'doctor'));
        $this->assertSame(['id', 'starts_at', 'ends_at', 'doctor', 'specialty'], array_keys($rows[0]));

        DB::table('marketplace_profiles')->update(['online_booking' => false]);
        $this->patient($this->token)->getJson('/api/v1/patient/facilities/grace-hospital/slots')->assertStatus(422)->assertJsonPath('error.code', 'not_bookable');
        DB::table('marketplace_profiles')->update(['online_booking' => true, 'status' => 'suspended']);
        $this->patient($this->token)->getJson('/api/v1/patient/facilities/grace-hospital/slots')->assertNotFound();
    }

    public function test_booking_holds_the_time_and_nobody_else_can_take_it(): void
    {
        $slot = $this->slot();
        $first = $this->book($this->token, $slot)->assertCreated()->assertJsonPath('data.status', 'new')->assertJsonPath('data.payment.status', 'at_hospital');
        $this->assertSame('held', $this->slotStatus($slot));
        $this->book($this->token, $slot)->assertOk()->assertJsonPath('data.reference', $first->json('data.reference'));     // a retried tap
        $this->assertSame(1, DB::table('booking_requests')->count());

        $second = $this->signUp(['email' => 'ngozi@example.test', 'first_name' => 'Ngozi']);
        $this->book($second, $slot)->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');
        $p = $this->makePatient($this->org, $this->f1);
        $this->staff($this->reception)->postJson('/api/v1/appointments', ['patient_id' => $p->id, 'slot_id' => $slot->id])->assertStatus(409);

        // Another person's booking looks like it does not exist.
        $ref = $first->json('data.reference');
        $this->patient($second)->getJson("/api/v1/patient/bookings/{$ref}")->assertNotFound();
        $this->patient($second)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertNotFound();
    }

    public function test_limits_and_wrong_input(): void
    {
        $slot = $this->slot();
        $this->book($this->token, $slot, ['service_id' => str_repeat('0', 26)])->assertStatus(422)->assertJsonPath('error.code', 'service_not_found');
        $this->assertSame('open', $this->slotStatus($slot));
        $this->book($this->token, $slot, ['consent' => false])->assertStatus(422);
        $elsewhere = $this->makeFacility($this->org, 'F2');
        $foreign = $this->makeSlot($this->org, $elsewhere, $this->membershipId($this->org, $this->doctor), now()->addHours(60)->startOfHour());
        $this->book($this->token, $foreign)->assertStatus(409);                       // a time of a facility that is not this listing
        $other = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->book($this->token, $slot)->assertCreated();
        $this->book($this->token, $this->slot(48, $other))->assertStatus(409)->assertJsonPath('error.code', 'same_time');
        config(['salora.patient_portal.max_open_bookings' => 1]);
        $this->book($this->token, $this->slot(72))->assertStatus(422)->assertJsonPath('error.code', 'too_many_bookings');
    }

    // ------------------------------------------------------------ the hospital answers

    public function test_the_hospital_confirms_and_matches_the_booking_to_a_new_patient(): void
    {
        $slot = $this->slot();
        $ref = $this->book($this->token, $slot)->json('data.reference');
        $id = $this->bookingId($ref);
        $row = $this->staff($this->manager)->getJson('/api/v1/marketplace/booking-requests?status=new')->assertOk()->json('data.0');
        $this->assertSame(['General consultation', '1990-05-17'], [$row['service'], $row['date_of_birth']]);
        $this->assertArrayNotHasKey('patient_account_id', $row);

        // Not confirmed yet, so there is nothing to match.
        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['register_new' => true])->assertStatus(409)->assertJsonPath('error.code', 'not_confirmed');
        $this->assertSame(0, DB::table('patients')->count(), 'A refused match leaves no patient behind.');

        $this->decide($ref, 'confirm')->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.starts_at', $slot->starts_at->toIso8601String());
        $this->assertSame('held', $this->slotStatus($slot));

        // The manager can run the listing but does not register patients.
        $this->staff($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['register_new' => true])->assertForbidden();
        $this->staff($this->manager)->getJson("/api/v1/marketplace/booking-requests/{$id}/patient-matches")->assertForbidden();

        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['register_new' => true])->assertOk();
        $appointment = DB::table('appointments')->first();
        $this->assertSame(['confirmed', $slot->id], [$appointment->status, $appointment->slot_id]);
        $this->assertSame('booked', $this->slotStatus($slot));
        $this->assertSame('Okeke', DB::table('patients')->where('id', $appointment->patient_id)->value('last_name'));
        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['register_new' => true])->assertStatus(409);
        $this->assertSame(1, DB::table('patients')->count());

        // Matching a booking makes an appointment. It does not open the record: that needs the code at the desk.
        $this->assertSame(0, DB::table('patient_account_links')->count());
        $this->patient($this->token)->getJson('/api/v1/patient/prescriptions')->assertOk()->assertJsonPath('meta.hospitals', []);

        // One entry, not two, and it follows what staff do to the appointment.
        $this->assertCount(1, $this->patient($this->token)->getJson('/api/v1/patient/appointments')->json('data'));
        $this->staff($this->reception)->postJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Doctor away'])->assertOk();
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.can_cancel', false);
    }

    public function test_an_existing_patient_is_suggested_instead_of_a_duplicate(): void
    {
        $known = $this->makePatient($this->org, $this->f1, ['first_name' => 'Chidi', 'last_name' => 'Okeke', 'date_of_birth' => '1990-05-17', 'sex' => 'male', 'phone' => '08031234567']);
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $id = $this->bookingId($ref);
        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'confirm'])->assertOk();
        $this->staff($this->reception)->getJson("/api/v1/marketplace/booking-requests/{$id}/patient-matches")->assertOk()->assertJsonPath('data.0.mrn', $known->mrn);
        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['register_new' => true])->assertStatus(409)->assertJsonPath('error.code', 'possible_duplicates');
        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['mrn' => 'MRN-9999999'])->assertNotFound();
        $this->staff($this->reception)->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['mrn' => $known->mrn])->assertOk();
        $this->assertSame($known->id, DB::table('appointments')->value('patient_id'));
    }

    public function test_declining_or_cancelling_opens_the_time_again(): void
    {
        $slot = $this->slot();
        $ref = $this->book($this->token, $slot)->json('data.reference');
        $this->decide($ref, 'decline', ['note' => 'The clinic is closed that day'])->assertOk();
        $this->assertSame('open', $this->slotStatus($slot));
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.status', 'declined')->assertJsonPath('data.message', 'The clinic is closed that day');

        $ref = $this->book($this->token, $slot)->assertCreated()->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('open', $this->slotStatus($slot));
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertStatus(409);

        // After it became an appointment, cancelling cancels that too.
        $ref = $this->book($this->token, $slot)->json('data.reference');
        $this->decide($ref, 'confirm');
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/patient', ['register_new' => true])->assertOk();
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(['cancelled', 'open'], [DB::table('appointments')->value('status'), $this->slotStatus($slot)]);
    }

    public function test_reception_sees_only_set_time_bookings_and_another_hospital_sees_none(): void
    {
        $this->flushHeaders();
        $this->postJson('/api/v1/public/facilities/grace-hospital/booking-requests', ['name' => 'Visitor One', 'phone' => '08055555555', 'preferred_date' => now()->addDays(3)->format('Y-m-d'), 'preferred_window' => 'any', 'consent' => true])->assertCreated();
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->assertCount(2, $this->staff($this->manager)->getJson('/api/v1/marketplace/booking-requests')->json('data'));
        $this->assertSame([$ref], array_column($this->staff($this->reception)->getJson('/api/v1/marketplace/booking-requests')->json('data'), 'reference'));
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.DB::table('booking_requests')->whereNull('slot_id')->value('id').'/decision', ['decision' => 'decline'])->assertNotFound();
        $this->staff($this->doctor)->getJson('/api/v1/marketplace/booking-requests')->assertForbidden();

        $b = $this->makeOrg('Other Org', 'professional');
        $clerk = $this->member($b, 'Receptionist');
        $this->assertSame([], $this->staff($clerk, $b)->getJson('/api/v1/marketplace/booking-requests')->assertOk()->json('data'));
        $this->staff($clerk, $b)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/decision', ['decision' => 'confirm'])->assertNotFound();
    }

    public function test_an_online_booking_is_found_among_the_appointments_until_it_is_one(): void
    {
        $slot = $this->slot();
        $ref = $this->book($this->token, $slot, ['note' => 'Headaches'])->assertCreated()->json('data.reference');
        $online = fn ($who, $org = null) => $this->staff($who, $org)->getJson('/api/v1/appointments/online')->assertOk()->json('data');

        // A doctor sees that somebody is coming, but not how to reach them: answering is not the doctor's work.
        $seen = $online($this->doctor);
        $this->assertCount(1, $seen);
        $this->assertSame([$ref, 'new', 'Chidi Okeke', 'General consultation', 'Headaches', $slot->starts_at->toIso8601String()], array_map(fn ($k) => $seen[0][$k], ['reference', 'status', 'name', 'service', 'note', 'starts_at']));
        $this->assertSame([], array_intersect(['phone', 'date_of_birth', 'sex', 'patient_account_id', 'phone_hash'], array_keys($seen[0])));
        $desk = $online($this->reception)[0];
        $this->assertSame(['1990-05-17', 'male', null, false], [$desk['date_of_birth'], $desk['sex'], $desk['price_minor'], $desk['paid']]);
        $this->assertStringEndsWith('8031234567', $desk['phone']);

        // Not for people without the appointments, another place of this hospital, or another hospital.
        $this->staff($this->member($this->org, 'Cashier', [$this->f1->id]))->getJson('/api/v1/appointments/online')->assertForbidden();
        $this->assertSame([], $online($this->member($this->org, 'Receptionist', [$this->makeFacility($this->org, 'F2')->id])));
        $b = $this->makeOrg('Other Org', 'professional');
        $this->assertSame([], $online($this->member($b, 'Receptionist'), $b));

        // It stays while it is confirmed without a patient record, and then moves over to the appointments.
        $this->decide($ref, 'confirm')->assertOk();
        $this->assertSame(['confirmed'], array_column($online($this->doctor), 'status'));
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/patient', ['register_new' => true])->assertOk();
        $this->assertSame([], $online($this->doctor));
        $this->assertSame(['Chidi Okeke'], array_column(array_column($this->staff($this->doctor)->getJson('/api/v1/appointments')->json('data'), 'patient'), 'name'));

        // One the patient cancels is gone at once.
        $ref = $this->book($this->token, $this->slot(72))->json('data.reference');
        $this->assertCount(1, $online($this->reception));
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk();
        $this->assertSame([], $online($this->reception));
    }

    public function test_unanswered_bookings_close_when_the_time_comes(): void
    {
        $slot = $this->slot();
        $ref = $this->book($this->token, $slot)->json('data.reference');
        Artisan::call('patient-bookings:expire');
        $this->assertSame('new', DB::table('booking_requests')->value('status'));
        $this->travel(3)->days();
        Artisan::call('patient-bookings:expire');
        $this->assertSame('expired', DB::table('booking_requests')->value('status'));
        $this->decide($ref, 'confirm')->assertStatus(409);
    }

    // ------------------------------------------------------------ paying

    public function test_paying_first_then_the_hospital_confirms_and_the_money_becomes_the_patients_deposit(): void
    {
        $this->withPaystack();
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertJsonPath('data.services.0.online_price_minor', 500000);
        $ref = $this->book($this->token, $this->slot())->assertCreated()->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.payment.amount_minor', 500000)->json('data.reference');
        $this->decide($ref, 'confirm')->assertStatus(409)->assertJsonPath('error.code', 'not_paid');

        $url = $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk()->json('data.checkout_url');
        $this->assertSame($url, $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->json('data.checkout_url'), 'Asking again gives the same page.');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'initialize') && $r['subaccount'] === 'ACCT_pretend' && $r['amount'] === 500000 && $r['bearer'] === 'subaccount' && $r['callback_url'] === "https://site.example.test/account/bookings/{$ref}");

        // Coming back without having paid changes nothing.
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertOk()->assertJsonPath('data.status', 'unpaid');
        $this->provider[$this->reference($ref)] = ['status' => 'abandoned', 'amount' => 500000];
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertJsonPath('data.status', 'unpaid');
        $this->provider[$this->reference($ref)] = ['status' => 'success', 'amount' => 500000];
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertJsonPath('data.status', 'new')->assertJsonPath('data.payment.status', 'paid');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertJsonPath('data.payment.status', 'paid');
        $this->assertSame(500000, $this->ledger('2200'), 'Counted once, as money held.');

        $this->decide($ref, 'confirm')->assertOk();
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/patient', ['register_new' => true])->assertOk();
        $deposit = DB::table('patient_deposits')->first();
        $this->assertSame([500000, 'online'], [(int) $deposit->amount_minor, $deposit->method]);
        $this->assertSame(500000, $this->ledger('2200'), 'Becoming a deposit does not count it again.');
    }

    public function test_a_payment_callback_is_only_believed_after_asking_the_provider(): void
    {
        $this->withPaystack();
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        $payment = $this->reference($ref);
        $body = json_encode(['event' => 'charge.success', 'data' => ['id' => 7, 'reference' => $payment, 'status' => 'success', 'amount' => 500000, 'currency' => 'NGN']]);
        $hook = function (string $signature) use ($body) {
            $this->flushHeaders();

            return $this->call('POST', '/api/v1/webhooks/payments/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
        };
        $hook('forged')->assertUnauthorized();
        $good = hash_hmac('sha512', $body, 'pretend-key');
        $hook($good)->assertOk()->assertJsonPath('outcome', 'ignored');                // signed, but the provider does not know of a payment
        $this->assertSame('unpaid', DB::table('booking_requests')->value('status'));
        $this->provider[$payment] = ['status' => 'success', 'amount' => 500000];
        $hook($good)->assertOk()->assertJsonPath('outcome', 'paid');
        $hook($good)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertSame(500000, $this->ledger('2200'));
    }

    public function test_money_for_a_booking_that_does_not_happen_is_owed_back_and_recorded_when_returned(): void
    {
        $this->withPaystack();
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        $this->provider[$this->reference($ref)] = ['status' => 'success', 'amount' => 500000];
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment");
        $this->decide($ref, 'decline')->assertOk();
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.payment.status', 'refund_due');

        $this->staff($this->reception)->getJson('/api/v1/marketplace/booking-refunds')->assertForbidden();
        $admin = $this->member($this->org, 'Hospital Administrator');
        $due = $this->staff($admin)->getJson('/api/v1/marketplace/booking-refunds')->assertOk()->json('data.0');
        $this->assertSame($ref, $due['booking']);
        $this->staff($admin)->postJson("/api/v1/marketplace/booking-refunds/{$due['id']}", ['reference' => 'RF-123'])->assertOk()->assertJsonPath('data.status', 'refunded');
        $this->staff($admin)->postJson("/api/v1/marketplace/booking-refunds/{$due['id']}", ['reference' => 'RF-124'])->assertStatus(409);
        $this->assertSame(0, $this->ledger('2200'));
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.payment.status', 'refunded');
    }

    public function test_unpaid_times_are_given_back_and_a_late_payment_is_owed_back(): void
    {
        $this->withPaystack();
        $slot = $this->slot();
        $ref = $this->book($this->token, $slot)->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        $this->travel(31)->minutes();
        Artisan::call('patient-bookings:expire');
        $this->assertSame(['expired', 'open'], [DB::table('booking_requests')->value('status'), $this->slotStatus($slot)]);
        $this->provider[$this->reference($ref)] = ['status' => 'success', 'amount' => 500000];
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertJsonPath('data.status', 'expired')->assertJsonPath('data.payment.status', 'refund_due');

        // Paid in time, but nobody came back to the website: the clean-up asks before giving the time away.
        $ref2 = $this->book($this->token, $slot)->assertCreated()->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref2}/pay")->assertOk();
        $this->provider[$this->reference($ref2)] = ['status' => 'success', 'amount' => 500000];
        $this->travel(31)->minutes();
        Artisan::call('patient-bookings:expire');
        $this->assertSame(['new', 'held'], [DB::table('booking_requests')->where('reference', $ref2)->value('status'), $this->slotStatus($slot)]);
    }

    /** A booking that is paid (when a price is set), confirmed and matched to a new patient. @return array{0: string, 1: string} reference and appointment id */
    private function attached($slot, bool $paid = false): array
    {
        $ref = $this->book($this->token, $slot)->assertCreated()->json('data.reference');
        $paid && $this->payFor($ref);
        $this->decide($ref, 'confirm')->assertOk();
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/patient', ['register_new' => true])->assertOk();

        return [$ref, DB::table('booking_requests')->where('reference', $ref)->value('appointment_id')];
    }

    private function payFor(string $ref): void
    {
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        $this->provider[$this->reference($ref)] = ['status' => 'success', 'amount' => 500000];
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertJsonPath('data.status', 'new');
    }

    public function test_cancelling_a_moved_booking_never_frees_the_first_time_someone_else_now_holds(): void
    {
        [$first, $second] = [$this->slot(48), $this->slot(72)];
        [$ref, $appointment] = $this->attached($first);
        $this->staff($this->reception)->postJson("/api/v1/appointments/{$appointment}/reschedule", ['slot_id' => $second->id, 'reason' => 'Doctor away'])->assertOk();
        $this->assertSame(['open', 'booked'], [$this->slotStatus($first), $this->slotStatus($second)]);
        $this->assertSame($second->id, DB::table('booking_requests')->where('reference', $ref)->value('slot_id'), 'The booking moved with its appointment.');

        $other = $this->signUp(['email' => 'ada@example.test', 'first_name' => 'Ada', 'phone' => '08039999999']);
        $this->book($other, $first)->assertCreated();
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(['held', 'open'], [$this->slotStatus($first), $this->slotStatus($second)]);
    }

    public function test_when_staff_cancel_the_appointment_the_booking_ends_and_the_person_is_free_to_book_again(): void
    {
        $this->withPaystack();
        $slot = $this->slot();
        [$ref, $appointment] = $this->attached($slot, true);
        $this->staff($this->reception)->postJson("/api/v1/appointments/{$appointment}/cancel", ['reason' => 'Doctor away'])->assertOk();
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.payment.status', 'refund_due');
        // The money cannot be both spent and returned: it left the patient's deposit, and it is still counted as held until someone returns it.
        $deposit = DB::table('patient_deposits')->first();
        $this->assertSame([(int) $deposit->amount_minor, 500000], [(int) $deposit->refunded_minor, $this->ledger('2200')]);
        $admin = $this->member($this->org, 'Hospital Administrator');
        $due = $this->staff($admin)->getJson('/api/v1/marketplace/booking-refunds')->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->staff($admin)->postJson("/api/v1/marketplace/booking-refunds/{$due}", ['reference' => 'RF-1'])->assertOk();
        $this->assertSame(0, $this->ledger('2200'));

        $again = $this->book($this->token, $slot)->assertCreated()->json('data.reference');
        $this->assertNotSame($ref, $again);
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$again}/cancel")->assertOk();
        $this->patient($this->token)->postJson('/api/v1/patient/close-account', ['password' => 'made-up-pass-1'])->assertOk();
    }

    public function test_a_patient_cancelling_a_matched_paid_booking_is_owed_the_money_unless_it_was_already_used(): void
    {
        $this->withPaystack();
        [$ref] = $this->attached($this->slot(48), true);
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk()->assertJsonPath('data.payment.status', 'refund_due');

        $mrn = DB::table('patients')->value('mrn');
        $ref2 = $this->book($this->token, $this->slot(72))->assertCreated()->json('data.reference');
        $this->payFor($ref2);
        $this->decide($ref2, 'confirm')->assertOk();
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref2).'/patient', ['mrn' => $mrn])->assertOk();
        DB::table('patient_deposits')->where('refunded_minor', 0)->update(['applied_minor' => 200000]);       // part of it already paid a bill
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref2}/cancel")->assertOk()->assertJsonPath('data.payment.status', 'paid');
        $this->assertSame(1, DB::table('patient_deposits')->where('applied_minor', 200000)->where('refunded_minor', 0)->count(), 'The rest is still a deposit staff can hand back.');
    }

    public function test_staff_can_call_off_a_confirmed_booking_until_it_has_an_appointment(): void
    {
        $this->withPaystack();
        $slot = $this->slot();
        $ref = $this->book($this->token, $slot)->json('data.reference');
        $this->payFor($ref);
        $this->decide($ref, 'confirm')->assertOk();
        $this->decide($ref, 'confirm')->assertStatus(409);
        $this->decide($ref, 'decline', ['note' => 'Doctor away'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertSame('open', $this->slotStatus($slot));
        $this->patient($this->token)->getJson("/api/v1/patient/bookings/{$ref}")->assertJsonPath('data.payment.status', 'refund_due');

        DB::table('marketplace_services')->update(['online_price_minor' => null]);
        [$ref2] = $this->attached($slot);
        $this->decide($ref2, 'decline')->assertStatus(409);
    }

    public function test_money_that_arrives_after_a_booking_ended_is_found_without_anyone_coming_back(): void
    {
        $this->withPaystack();
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/cancel")->assertOk();
        Artisan::call('patient-bookings:find-late-payments');
        $this->assertSame('pending', BookingPayment::withoutGlobalScopes()->value('status'));
        $this->provider[$this->reference($ref)] = ['status' => 'success', 'amount' => 500000];
        Artisan::call('patient-bookings:find-late-payments');
        Artisan::call('patient-bookings:find-late-payments');
        $this->assertSame(['refund_due', 500000], [BookingPayment::withoutGlobalScopes()->value('status'), $this->ledger('2200')]);
    }

    public function test_a_hospital_taken_off_the_marketplace_cannot_be_paid(): void
    {
        $this->withPaystack();
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        DB::table('marketplace_profiles')->update(['status' => 'suspended']);
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertStatus(503)->assertJsonPath('error.code', 'payment_unavailable');
    }

    public function test_a_closed_account_cannot_be_registered_as_a_patient(): void
    {
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->decide($ref, 'confirm')->assertOk();
        $this->travel(3)->days();
        $this->patient($this->token)->postJson('/api/v1/patient/close-account', ['password' => 'made-up-pass-1'])->assertOk();
        $this->staff($this->reception)->postJson('/api/v1/marketplace/booking-requests/'.$this->bookingId($ref).'/patient', ['register_new' => true])->assertStatus(409)->assertJsonPath('error.code', 'account_closed');
        $this->assertSame(0, DB::table('patients')->count());
    }

    public function test_a_signed_message_that_is_not_about_a_payment_is_accepted_and_ignored(): void
    {
        $this->withPaystack();
        $body = json_encode(['event' => 'customeridentification.success', 'data' => ['customer_code' => 'CUS_x']]);
        $this->flushHeaders();
        $this->call('POST', '/api/v1/webhooks/payments/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'pretend-key'), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertOk()->assertJsonPath('outcome', 'ignored');
    }

    public function test_a_wrong_amount_is_never_taken_as_paid(): void
    {
        $this->withPaystack();
        $ref = $this->book($this->token, $this->slot())->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertOk();
        $this->provider[$this->reference($ref)] = ['status' => 'success', 'amount' => 100];
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/check-payment")->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.payment.status', 'checking');
        $this->assertSame(['needs_review', 0], [BookingPayment::withoutGlobalScopes()->value('status'), $this->ledger('2200')]);
    }

    public function test_without_a_provider_or_a_hospital_account_people_pay_at_the_hospital(): void
    {
        DB::table('marketplace_services')->where('id', $this->serviceId)->update(['online_price_minor' => 500000]);
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertJsonPath('data.services.0.online_price_minor', null);
        $ref = $this->book($this->token, $this->slot())->assertJsonPath('data.status', 'new')->assertJsonPath('data.payment.status', 'at_hospital')->json('data.reference');
        $this->patient($this->token)->postJson("/api/v1/patient/bookings/{$ref}/pay")->assertStatus(409);
        // A hospital cannot set where its money goes; only the platform can.
        $this->staff($this->manager)->putJson("/api/v1/platform/marketplace/profiles/{$this->profile->id}/settlement-account", ['settlement_account' => 'ACCT_mine'])->assertForbidden();
        $this->staff($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", ['display_name' => 'Grace Hospital', 'facility_type' => 'hospital', 'state' => 'Lagos', 'city' => 'Ikeja', 'phone' => '08030000000', 'settlement_account' => 'ACCT_mine'])->assertOk();
        $this->assertNull(DB::table('marketplace_profiles')->value('settlement_account'));
    }

    public function test_a_hospital_turns_online_booking_on_and_off_and_links_doctors_to_their_schedules(): void
    {
        $doctor = $this->membershipId($this->org, $this->doctor);
        $this->inTenant($this->org, fn () => \App\Modules\Scheduling\Models\DoctorSchedule::query()->create(['facility_id' => $this->f1->id, 'provider_membership_id' => $doctor, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00', 'slot_minutes' => 30, 'valid_from' => now()->toDateString(), 'is_active' => true]));
        $listing = $this->staff($this->manager)->getJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile")->assertOk()->assertJsonPath('data.takes_online_payment', false)->json('data');
        $this->assertSame([['membership_id' => $doctor, 'name' => $this->doctor->name]], $listing['scheduled_staff']);

        $url = "/api/v1/marketplace-profiles/{$this->profile->id}/online-booking";
        $this->staff($this->manager)->putJson($url, ['online_booking' => false])->assertOk()->assertJsonPath('data.online_booking', false)->assertJsonPath('data.status', 'published');
        $this->patient($this->token)->getJson('/api/v1/patient/facilities/grace-hospital/slots')->assertStatus(422);
        $this->staff($this->manager)->putJson($url, [])->assertStatus(422);
        $this->staff($this->reception)->putJson($url, ['online_booking' => true])->assertForbidden();

        $other = $this->makeOrg('Other Org', 'professional');
        $f2 = $this->makeFacility($other, 'F2', 'Other F2');
        $this->staff($this->member($other, 'Facility Manager', [$f2->id]), $other)->putJson($url, ['online_booking' => true])->assertNotFound();
    }
}
