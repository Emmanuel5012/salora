<?php

namespace Tests\Support;

use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use Illuminate\Testing\TestResponse;

/** One hospital with a published listing that takes online bookings, and helpers to act as staff or as a patient. */
trait MakesPatientPortal
{
    protected $org;

    protected $f1;

    protected $doctor;

    protected $manager;

    protected $reception;

    protected MarketplaceProfile $profile;

    protected string $serviceId;

    protected function setUpHospital(): void
    {
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Portal Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1', 'Internal F1');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->manager = $this->member($this->org, 'Facility Manager', [$this->f1->id]);
        $this->reception = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        [$this->profile, $this->serviceId] = $this->inTenant($this->org, function () {
            $p = new MarketplaceProfile(['facility_id' => $this->f1->id, 'display_name' => 'Grace Hospital', 'facility_type' => 'hospital', 'state' => 'Lagos', 'city' => 'Ikeja', 'phone' => '08030000000', 'online_booking' => true]);
            $p->forceFill(['slug' => 'grace-hospital', 'status' => 'published'])->save();
            $s = ServiceListing::query()->create(['profile_id' => $p->id, 'name' => 'General consultation', 'category' => 'consultation', 'price_from_minor' => 500000]);

            return [$p->refresh(), $s->id];
        });
    }

    protected function staff($user, $org = null): static
    {
        $this->flushHeaders();

        return $this->actingAsMember($user, $org ?? $this->org);
    }

    protected function patient(string $token): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    protected function registerBody(array $extra = []): array
    {
        return array_merge(['first_name' => 'Chidi', 'last_name' => 'Okeke', 'email' => 'chidi@example.test', 'phone' => '0803 123 4567', 'date_of_birth' => '1990-05-17', 'sex' => 'male',
            'password' => 'made-up-pass-1', 'consent' => true, 'device_name' => 'test'], $extra);
    }

    /** @return string the new patient's token */
    protected function signUp(array $extra = []): string
    {
        $this->flushHeaders();

        return $this->postJson('/api/v1/patient/register', $this->registerBody($extra))->assertCreated()->json('data.token');
    }

    protected function slot(int $hoursAhead = 48, $doctor = null)
    {
        return $this->makeSlot($this->org, $this->f1, $this->membershipId($this->org, $doctor ?? $this->doctor), now()->addHours($hoursAhead)->startOfHour());
    }

    protected function book(string $token, $slot, array $extra = []): TestResponse
    {
        return $this->patient($token)->postJson('/api/v1/patient/facilities/grace-hospital/bookings', array_merge(['slot_id' => $slot->id, 'service_id' => $this->serviceId, 'consent' => true], $extra));
    }

    protected function bookingId(string $reference): string
    {
        return \Illuminate\Support\Facades\DB::table('booking_requests')->where('reference', $reference)->value('id');
    }

    /** Reception connects this account to a patient record with the code from the app. */
    protected function connect(string $token, string $patientId, array $extra = []): TestResponse
    {
        $code = $this->patient($token)->postJson('/api/v1/patient/connect-code')->assertOk()->json('data.code');

        return $this->staff($this->reception)->postJson("/api/v1/patients/{$patientId}/app-access", array_merge(['code' => $code, 'identity_checked' => true], $extra));
    }
}
