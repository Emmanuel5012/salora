<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Communication\Models\OutboundMessage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** The death certificate, the mortuary chain of custody and the family notice. */
class DeathAftercareTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $nurse;

    private $admin;

    private $receptionist;

    private $mortuaryF2;

    private $accountant;

    private $patient;

    private string $death;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Mortuary Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1', 'General Hospital');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->receptionist = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $this->mortuaryF2 = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $this->accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->death = $this->as($this->doctor)->postJson("/api/v1/patients/{$this->patient->id}/death", ['facility_id' => $this->f1->id, 'died_at' => now()->subHours(2)->toIso8601String(), 'place' => 'ward'])
            ->assertCreated()->json('data.id');
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function certify(array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->doctor)->postJson("/api/v1/death-records/{$this->death}/certificate", $extra + ['immediate_cause' => 'Cardiorespiratory arrest', 'antecedent_cause' => 'Septic shock',
            'underlying_cause' => 'Pneumonia', 'underlying_code' => 'J18.9', 'manner' => 'natural']);
    }

    private function receive(array $extra = [])
    {
        return $this->as($this->nurse)->postJson("/api/v1/death-records/{$this->death}/mortuary", $extra + ['location' => 'Bay 2', 'belongings' => 'Wristwatch, phone']);
    }

    private function release(string $case, array $extra = [])
    {
        return $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case}/release", $extra + ['collector_name' => 'Chidi Okafor', 'relationship' => 'Son', 'id_type' => 'National ID', 'id_reference' => 'NIN-12345678901']);
    }

    // ------------------------------------------------------------ certificate

    public function test_a_doctor_issues_one_certificate_that_is_voided_to_be_corrected(): void
    {
        $this->certify([], $this->nurse)->assertForbidden();
        $this->certify(['underlying_code' => 'ZZ99'])->assertStatus(422)->assertJsonPath('error.code', 'unknown_code');
        $this->certify(['manner' => 'witchcraft'])->assertStatus(422);
        $cert = $this->certify()->assertCreated()->assertJsonPath('data.number', 'DC-000001')->assertJsonPath('data.coroner_referral_required', false)->json('data');
        $this->assertStringNotContainsString('Septic', (string) DB::table('death_certificates')->value('antecedent_cause'), 'Encrypted at rest.');
        $this->certify()->assertStatus(409)->assertJsonPath('error.code', 'certificate_exists');

        $doc = $this->as($this->nurse)->getJson("/api/v1/death-certificates/{$cert['id']}/document")->assertOk()->json('data');
        $this->assertSame('medical_certificate_of_cause_of_death', $doc['type']);
        $this->assertSame('Cardiorespiratory arrest', $doc['cause']['immediate']);
        $this->assertSame('J18.9', $doc['cause']['underlying_code']);
        $this->assertSame($this->patient->mrn, $doc['deceased']['mrn']);
        $this->assertSame('General Hospital', $doc['facility']['name']);
        $this->assertStringContainsString('not a civil death registration', $doc['notice']);
        $this->assertTrue(AuditLog::query()->where('action', 'death_certificate.viewed')->exists());
        $this->as($this->receptionist)->getJson("/api/v1/death-certificates/{$cert['id']}/document")->assertForbidden();

        $this->as($this->doctor)->postJson("/api/v1/death-certificates/{$cert['id']}/void", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/death-certificates/{$cert['id']}/void", ['reason' => 'Wrong underlying cause recorded'])->assertOk()->assertJsonPath('data.status', 'void');
        $this->as($this->doctor)->postJson("/api/v1/death-certificates/{$cert['id']}/void", ['reason' => 'Wrong underlying cause recorded'])->assertStatus(409);
        $this->certify(['underlying_code' => 'J15.9'])->assertStatus(422);   // not in the starter catalogue
        $this->certify(['immediate_cause' => 'Respiratory failure'])->assertCreated()->assertJsonPath('data.number', 'DC-000002');
        $this->assertCount(2, $this->as($this->nurse)->getJson("/api/v1/death-records/{$this->death}/certificates")->json('data'));
    }

    public function test_a_death_that_is_not_natural_is_flagged_for_the_coroner(): void
    {
        $this->certify(['manner' => 'accident'])->assertCreated()->assertJsonPath('data.coroner_referral_required', true);
    }

    public function test_the_database_allows_one_standing_certificate_per_death(): void
    {
        $this->certify()->assertCreated();
        $row = (array) DB::table('death_certificates')->first();
        $row['id'] = (string) \Illuminate\Support\Str::ulid();
        $row['number'] = 'DC-999999';
        $this->expectException(QueryException::class);
        DB::table('death_certificates')->insert($row);
    }

    // ------------------------------------------------------------ mortuary

    public function test_the_body_is_tracked_from_receipt_to_release_and_never_held_for_a_bill(): void
    {
        // an unpaid invoice exists: it is not the mortuary's business
        $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/items", ['type' => 'manual', 'description' => 'Ward', 'category' => 'bed', 'unit_price_minor' => 5000000])->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/issue")->assertOk();

        $this->as($this->receptionist)->postJson("/api/v1/death-records/{$this->death}/mortuary")->assertForbidden();
        $case = $this->receive()->assertCreated()->assertJsonPath('data.tag_number', 'MORT-000001')->json('data');
        $this->receive()->assertStatus(409)->assertJsonPath('error.code', 'already_received');
        $this->assertStringNotContainsString('Wristwatch', (string) DB::table('mortuary_cases')->value('belongings'), 'Encrypted at rest.');

        $this->release($case['id'])->assertStatus(409)->assertJsonPath('error.code', 'certificate_required');
        $this->certify()->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case['id']}/move", ['location' => 'Bay 5'])->assertOk()->assertJsonPath('data.location', 'Bay 5');
        $this->release($case['id'], ['id_reference' => 'a'])->assertStatus(422);
        $done = $this->release($case['id'])->assertOk()->json('data');
        $this->assertSame('released', $done['status']);
        $this->assertSame('Chidi Okafor', $done['released_to_name']);
        $this->assertStringNotContainsString('NIN-12345678901', (string) DB::table('mortuary_cases')->value('released_to_id'), 'The identity reference is encrypted.');

        $detail = $this->as($this->nurse)->getJson("/api/v1/mortuary-cases/{$case['id']}")->assertOk()->json('data');
        $this->assertSame(['received', 'moved', 'released'], array_column($detail['events'], 'event'));
        $this->assertSame('National ID: NIN-12345678901', $detail['released_to_id']);
        $this->release($case['id'])->assertStatus(409)->assertJsonPath('error.code', 'case_closed');
        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case['id']}/move", ['location' => 'Bay 9'])->assertStatus(409);
        $this->assertSame(1, $this->as($this->admin)->getJson('/api/v1/mortuary-cases?status=released')->assertOk()->json('data') ? 1 : 0);

        // events cannot be rewritten
        $this->expectException(QueryException::class);
        DB::table('mortuary_events')->update(['note' => 'changed']);
    }

    public function test_a_death_that_is_not_natural_needs_a_coroner_hold_lifted_before_release(): void
    {
        $this->certify(['manner' => 'accident'])->assertCreated();
        $case = $this->receive()->json('data.id');
        $this->release($case)->assertStatus(409)->assertJsonPath('error.code', 'coroner_clearance_required');

        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case}/hold", ['reason' => 'coroner', 'note' => 'Road traffic accident'])->assertOk()->assertJsonPath('data.hold_reason', 'coroner');
        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case}/hold", ['reason' => 'police'])->assertStatus(409)->assertJsonPath('error.code', 'already_on_hold');
        $this->release($case)->assertStatus(409)->assertJsonPath('error.code', 'on_hold');
        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case}/hold/lift", ['reference' => 'x'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case}/hold/lift", ['reference' => 'CORONER-2026-0117'])->assertOk()->assertJsonPath('data.hold_reason', null);
        $this->as($this->nurse)->postJson("/api/v1/mortuary-cases/{$case}/hold/lift", ['reference' => 'CORONER-2026-0117'])->assertStatus(409)->assertJsonPath('error.code', 'not_on_hold');
        $this->release($case)->assertOk();
        $events = array_column($this->as($this->nurse)->getJson("/api/v1/mortuary-cases/{$case}")->json('data.events'), 'event');
        $this->assertSame(['received', 'hold', 'hold_lifted', 'released'], $events);
        $this->assertTrue(AuditLog::query()->where('action', 'mortuary.released')->exists());
    }

    public function test_once_the_body_is_released_the_certificate_and_death_record_are_fixed(): void
    {
        $cert = $this->certify()->json('data.id');
        $case = $this->receive()->json('data.id');
        $this->release($case)->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/death-certificates/{$cert}/void", ['reason' => 'Changed my mind later'])->assertStatus(409)->assertJsonPath('error.code', 'already_released');
        $this->as($this->admin)->postJson("/api/v1/patients/{$this->patient->id}/death/reverse", ['reason' => 'Recorded on the wrong patient'])->assertStatus(409)->assertJsonPath('error.code', 'already_released');
        $this->assertSame('deceased', DB::table('patients')->where('id', $this->patient->id)->value('status'));
    }

    public function test_reversing_a_death_voids_the_certificate_and_cancels_the_mortuary_case(): void
    {
        $cert = $this->certify()->json('data.id');
        $case = $this->receive()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/patients/{$this->patient->id}/death/reverse", ['reason' => 'Recorded on the wrong patient'])->assertOk();
        $this->assertNotNull(DB::table('death_certificates')->where('id', $cert)->value('voided_at'));
        $this->assertSame('cancelled', DB::table('mortuary_cases')->where('id', $case)->value('status'));
        $this->assertContains('cancelled', array_column($this->as($this->nurse)->getJson("/api/v1/mortuary-cases/{$case}")->json('data.events'), 'event'));
        $this->certify()->assertStatus(409)->assertJsonPath('error.code', 'death_reversed');
        $this->receive()->assertStatus(409)->assertJsonPath('error.code', 'death_reversed');
    }

    public function test_the_mortuary_is_limited_to_the_callers_facility(): void
    {
        $case = $this->receive()->json('data.id');
        $this->as($this->mortuaryF2)->getJson("/api/v1/mortuary-cases/{$case}")->assertNotFound();
        $this->as($this->mortuaryF2)->postJson("/api/v1/death-records/{$this->death}/mortuary")->assertNotFound();
        $this->assertSame([], $this->as($this->mortuaryF2)->getJson('/api/v1/mortuary-cases')->json('data'));
        $this->assertCount(1, $this->as($this->nurse)->getJson('/api/v1/mortuary-cases?tag=MORT-000001')->json('data'));
        $this->as($this->mortuaryF2)->postJson("/api/v1/death-records/{$this->death}/notify-next-of-kin")->assertNotFound();
    }

    // ------------------------------------------------------------ family

    public function test_the_family_is_asked_to_get_in_touch_without_being_told_why(): void
    {
        $this->as($this->nurse)->postJson("/api/v1/death-records/{$this->death}/notify-next-of-kin")->assertStatus(422)->assertJsonPath('error.code', 'no_next_of_kin');
        $this->inTenant($this->org, function () {
            $this->patient->contacts()->create(['kind' => 'self', 'phone' => '08000000000', 'is_primary' => true]);
            $this->patient->contacts()->create(['kind' => 'next_of_kin', 'name' => 'Chidi', 'phone' => '08031112222', 'email' => 'chidi@example.com']);
        });
        $this->as($this->receptionist)->postJson("/api/v1/death-records/{$this->death}/notify-next-of-kin")->assertForbidden();

        $res = $this->as($this->doctor)->postJson("/api/v1/death-records/{$this->death}/notify-next-of-kin")->assertOk()->json('data');
        $this->assertSame(['queued' => 2, 'skipped' => 0, 'contacts' => 1], $res);
        $messages = OutboundMessage::withoutGlobalScopes()->get();
        $this->assertCount(2, $messages);
        $this->assertEqualsCanonicalizing(['08031112222', 'chidi@example.com'], $messages->pluck('recipient')->all());
        foreach ($messages as $m) {
            $text = $m->subject.' '.$m->body;
            $this->assertStringContainsString('General Hospital', $text);
            $this->assertStringNotContainsStringIgnoringCase('died', $text);
            $this->assertStringNotContainsStringIgnoringCase('death', $text);
            $this->assertStringNotContainsString($this->patient->last_name, $text, 'No name, no detail.');
            $this->assertNotSame('08000000000', $m->recipient, 'The patient\'s own number is never used.');
        }
        $again = $this->as($this->doctor)->postJson("/api/v1/death-records/{$this->death}/notify-next-of-kin")->assertOk()->json('data');
        $this->assertSame(0, $again['queued'], 'Each contact is messaged once per death.');
        $this->assertSame(2, OutboundMessage::withoutGlobalScopes()->count());
        $this->assertNotNull(DB::table('death_records')->where('id', $this->death)->value('next_of_kin_notified_at'));
        $this->assertTrue(AuditLog::query()->where('action', 'patient.next_of_kin_notified')->exists());
    }
}
