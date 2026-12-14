<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Diagnosis history and corrections, prescription numbers/expiry/duplicates/revision/documents, and the two-sided referral workflow. */
class ClinicalWorkflowTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $doctor2;

    private $nurse;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Workflow Org', 'enterprise');
        $this->f1 = $this->makeFacility($this->org, 'F1', 'General Hospital');
        $this->f2 = $this->makeFacility($this->org, 'F2', 'Cardiac Centre');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctor2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(["type" => "data_sharing", "granted" => true, "granted_at" => now()]));   // referrals need the patient's consent to share
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function encounter($patient = null): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => $this->f1->id,
            'type' => 'outpatient', 'chief_complaint' => 'Chest discomfort'])->assertCreated()->json('data.id');
    }

    private function code(string $q): int
    {
        return $this->as($this->doctor)->getJson('/api/v1/diagnoses?q='.$q)->assertOk()->json('data.0.id');
    }

    private function rx(string $enc, string $drug = 'Paracetamol', array $extra = [], $user = null, array $item = [])
    {
        return $this->as($user ?? $this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", [
            'items' => [$item + ['medication_name' => $drug, 'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'three times daily', 'duration_days' => 5, 'quantity' => 15]],
        ] + $extra);
    }

    // ------------------------------------------------------------ diagnoses

    public function test_the_same_diagnosis_cannot_be_active_twice_on_an_encounter(): void
    {
        $enc = $this->encounter();
        $i10 = $this->code('hypertension');
        $first = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $i10])->assertCreated()->json('data.id');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $i10])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_diagnosis');

        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['description' => 'Tension headache'])->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['description' => 'tension HEADACHE'])->assertStatus(409);

        // once ruled out, it may be recorded again
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$first}", ['status' => 'ruled_out'])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $i10])->assertCreated();
    }

    public function test_corrections_keep_the_record_and_need_a_reason(): void
    {
        $enc = $this->encounter();
        $a = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $this->code('hypertension'), 'is_primary' => true])->json('data.id');
        $b = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['description' => 'Anxiety'])->json('data.id');

        // making B primary un-primaries A
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$b}", ['is_primary' => true])->assertOk();
        $this->assertSame(0, (int) DB::table('encounter_diagnoses')->where('id', $a)->value('is_primary'));

        // entered in error needs a reason, clears primary, records who and when
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$b}", ['status' => 'entered_in_error'])->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$b}", ['status' => 'entered_in_error', 'reason' => 'Recorded on the wrong patient'])
            ->assertOk()->assertJsonPath('data.is_primary', false)->assertJsonPath('data.status_reason', 'Recorded on the wrong patient');
        $row = DB::table('encounter_diagnoses')->where('id', $b)->first();
        $this->assertNotNull($row->status_changed_at);
        $this->assertNotNull($row->status_changed_by);

        // it stays on record but is hidden by default, and is frozen
        $this->assertCount(1, $this->as($this->doctor)->getJson("/api/v1/encounters/{$enc}/diagnoses")->json('data'));
        $this->assertCount(2, $this->as($this->doctor)->getJson("/api/v1/encounters/{$enc}/diagnoses?include_errors=1")->json('data'));
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$b}", ['status' => 'active'])->assertStatus(422)->assertJsonPath('error.code', 'diagnosis_closed');

        // a ruled-out diagnosis cannot be primary
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$a}", ['status' => 'ruled_out', 'is_primary' => true])->assertStatus(422)->assertJsonPath('error.code', 'not_active');
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$a}", ['status' => 'ruled_out'])->assertOk()->assertJsonPath('data.is_primary', false);
    }

    public function test_a_patients_diagnosis_history_spans_encounters_and_respects_facility_scope(): void
    {
        $e1 = $this->encounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$e1}/diagnoses", ['catalogue_id' => $this->code('hypertension')])->assertCreated();
        $d2 = $this->as($this->doctor)->postJson("/api/v1/encounters/{$e1}/diagnoses", ['description' => 'Anxiety'])->json('data.id');
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$d2}", ['status' => 'resolved'])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$e1}/complete", ['disposition' => 'discharged'])->assertOk();
        $e2 = $this->encounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$e2}/diagnoses", ['catalogue_id' => $this->code('asthma')])->assertCreated();
        $wrong = $this->as($this->doctor)->postJson("/api/v1/encounters/{$e2}/diagnoses", ['description' => 'Typo'])->json('data.id');
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$wrong}", ['status' => 'entered_in_error', 'reason' => 'Typed in error'])->assertOk();

        $all = $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/diagnoses")->assertOk()->json('data');
        $this->assertCount(3, $all, 'Entered-in-error is excluded by default.');
        $this->assertCount(2, $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/diagnoses?active=1")->json('data'));
        $this->assertCount(1, $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/diagnoses?status=resolved")->json('data'));
        $this->assertTrue(AuditLog::query()->where('action', 'diagnoses.patient_history_viewed')->exists());

        $this->assertSame([], $this->as($this->doctor2)->getJson("/api/v1/patients/{$this->patient->id}/diagnoses")->json('data'), 'A doctor at another facility sees none of it.');
        $this->as($this->doctor2)->getJson("/api/v1/encounters/{$e1}/diagnoses")->assertNotFound();
    }

    // ------------------------------------------------------------ prescriptions

    public function test_prescriptions_get_numbers_and_an_expiry_and_a_printable_document(): void
    {
        $enc = $this->encounter();
        $one = $this->rx($enc)->assertCreated();
        $two = $this->rx($enc, 'Amoxicillin')->assertCreated();
        $this->assertSame('RX-000001', $one->json('data.prescription_number'));
        $this->assertSame('RX-000002', $two->json('data.prescription_number'));
        $validUntil = \Carbon\Carbon::parse($one->json('data.valid_until'));
        $this->assertTrue($validUntil->between(now()->addDays(29), now()->addDays(31)));

        $doc = $this->as($this->doctor)->getJson('/api/v1/prescriptions/'.$one->json('data.id').'/document')->assertOk()->json('data');
        $this->assertSame('prescription', $doc['type']);
        $this->assertSame('RX-000001', $doc['number']);
        $this->assertSame('General Hospital', $doc['issuer']['facility']);
        $this->assertSame($this->patient->mrn, $doc['patient']['mrn']);
        $this->assertSame('Paracetamol', $doc['items'][0]['medication']);
        $this->assertNotNull($doc['prescriber']);
        $this->assertFalse($doc['expired']);
        $this->assertArrayNotHasKey('allergy_override_reason', $doc);
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.document_viewed')->exists());

        $this->as($this->doctor2)->getJson('/api/v1/prescriptions/'.$one->json('data.id').'/document')->assertNotFound();
    }

    public function test_the_same_medicine_twice_in_one_prescription_is_refused(): void
    {
        $enc = $this->encounter();
        $item = ['medication_name' => 'Ibuprofen', 'dose' => '400 mg', 'route' => 'oral', 'frequency' => 'twice daily'];
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [$item, ['medication_name' => ' ibuprofen '] + $item]])
            ->assertStatus(422)->assertJsonPath('error.code', 'duplicate_item');
        $this->assertSame(0, DB::table('prescriptions')->count());
    }

    public function test_duplicate_therapy_needs_a_reason_and_is_audited(): void
    {
        $e1 = $this->encounter();
        $first = $this->rx($e1, 'Metformin', [], null, ['duration_days' => 30])->assertCreated();
        $e2 = $this->encounter();

        $blocked = $this->rx($e2, 'metformin', [], null, ['duration_days' => 30])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_therapy');
        $this->assertSame($first->json('data.prescription_number'), $blocked->json('error.details.duplicates.0.prescription_number'));
        $this->rx($e2, 'Metformin', ['duplicate_override_reason' => 'too short'])->assertStatus(409);
        $this->assertSame(1, DB::table('prescriptions')->count());

        $id = $this->rx($e2, 'Metformin', ['duplicate_override_reason' => 'Dose being changed; old supply to be returned.'])->assertCreated()->json('data.id');
        $this->assertNotNull(DB::table('prescriptions')->where('id', $id)->value('duplicate_override_reason'));
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.duplicate_override')->where('entity_id', $id)->exists());

        // a different medicine is unaffected
        $this->rx($e2, 'Amlodipine')->assertCreated();
    }

    public function test_cancelled_or_finished_courses_do_not_count_as_current_therapy(): void
    {
        $e1 = $this->encounter();
        $a = $this->rx($e1, 'Metformin')->assertCreated()->json('data.id');
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$a}/cancel", ['reason' => 'Entered for the wrong patient'])->assertOk();
        $b = $this->rx($e1, 'Metformin')->assertCreated()->json('data.id');   // cancelled one does not block

        DB::table('prescriptions')->where('id', $b)->update(['created_at' => now()->subDays(10)]);   // a 5-day course that ended 5 days ago
        $this->rx($e1, 'Metformin')->assertCreated();
    }

    public function test_revising_cancels_the_original_and_links_the_new_one(): void
    {
        $enc = $this->encounter();
        $orig = $this->rx($enc, 'Amoxicillin')->assertCreated()->json('data');
        $colleague = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $body = ['reason' => 'Dose too low', 'items' => [['medication_name' => 'Amoxicillin', 'dose' => '1 g', 'route' => 'oral', 'frequency' => 'twice daily', 'duration_days' => 7]]];

        $this->as($colleague)->postJson("/api/v1/prescriptions/{$orig['id']}/revise", $body)->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$orig['id']}/revise", ['reason' => 'x'] + $body)->assertStatus(422);

        $new = $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$orig['id']}/revise", $body)->assertCreated()->json('data');
        $this->assertSame($orig['id'], $new['replaces_prescription_id']);
        $this->assertSame('issued', $new['status']);
        $this->assertNotSame($orig['prescription_number'], $new['prescription_number']);
        $old = DB::table('prescriptions')->where('id', $orig['id'])->first();
        $this->assertSame('cancelled', $old->status);
        $this->assertSame('Revised: Dose too low', $old->cancel_reason);
        $this->assertSame('1 g', DB::table('prescription_items')->where('prescription_id', $new['id'])->value('dose'));
        $this->assertSame('500 mg', DB::table('prescription_items')->where('prescription_id', $orig['id'])->value('dose'), 'The original items are untouched.');

        $doc = $this->as($this->doctor)->getJson("/api/v1/prescriptions/{$new['id']}/document")->json('data');
        $this->assertSame($orig['prescription_number'], $doc['replaces']);

        // the original is closed, so revising it again fails and creates nothing
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$orig['id']}/revise", $body)->assertStatus(422)->assertJsonPath('error.code', 'invalid_transition');
        $this->assertSame(2, DB::table('prescriptions')->count());
    }

    public function test_a_failed_revision_leaves_the_original_in_force(): void
    {
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Penicillin', 'severity' => 'severe']));
        $enc = $this->encounter();
        $orig = $this->rx($enc, 'Paracetamol')->assertCreated()->json('data.id');

        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$orig}/revise", ['reason' => 'Change drug', 'items' => [['medication_name' => 'Penicillin V', 'dose' => '250 mg', 'route' => 'oral', 'frequency' => 'daily']]])
            ->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $this->assertSame('issued', DB::table('prescriptions')->where('id', $orig)->value('status'), 'The cancel is rolled back with the failed issue.');
    }

    public function test_the_pharmacy_refuses_to_approve_or_dispense_an_expired_prescription_but_can_reject_it(): void
    {
        $pharmacist = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $enc = $this->encounter();
        $rx = $this->rx($enc)->assertCreated()->json('data.id');
        DB::table('prescriptions')->where('id', $rx)->update(['valid_until' => now()->subMinute()]);

        $this->as($pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'approved'])->assertStatus(409)->assertJsonPath('error.code', 'prescription_expired');
        $this->as($pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'rejected', 'notes' => 'Expired before presentation'])->assertOk();

        $doc = $this->as($this->doctor)->getJson("/api/v1/prescriptions/{$rx}/document")->json('data');
        $this->assertFalse($doc['expired'], 'A rejected prescription is not shown as merely expired.');

        $older = $this->rx($enc, 'Zinc')->assertCreated()->json('data.id');
        DB::table('prescriptions')->where('id', $older)->update(['valid_until' => null]);   // issued before expiry existed: never expires
        $this->as($pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$older}/verify", ['outcome' => 'approved'])->assertStatus(422)->assertJsonPath('error.code', 'unmapped_items');
    }

    // ------------------------------------------------------------ referrals

    private function refer(string $enc, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->doctor)->postJson("/api/v1/encounters/{$enc}/referrals", $extra + ['to_facility_id' => $this->f2->id, 'specialty' => 'cardiology', 'urgency' => 'urgent', 'reason' => 'Uncontrolled hypertension, needs echo']);
    }

    public function test_referrals_are_numbered_and_guarded_at_creation(): void
    {
        $enc = $this->encounter();
        $this->refer($enc)->assertCreated()->assertJsonPath('data.referral_number', 'RFL-000001')->assertJsonPath('data.status', 'issued');
        $this->refer($enc)->assertStatus(409)->assertJsonPath('error.code', 'duplicate_referral');
        $this->refer($enc, ['specialty' => 'nephrology'])->assertCreated()->assertJsonPath('data.referral_number', 'RFL-000002');
        $this->refer($enc, ['to_facility_id' => $this->f1->id])->assertStatus(422)->assertJsonPath('error.code', 'self_referral');
        $this->refer($enc, ['to_facility_id' => null, 'to_name' => 'Lagos Eye Clinic', 'specialty' => 'ophthalmology'])->assertCreated();
        $this->refer($enc, ['to_facility_id' => null, 'to_name' => ' lagos eye clinic ', 'specialty' => 'Ophthalmology'])->assertStatus(409);
        $this->refer($enc, ['to_facility_id' => null, 'reason' => 'No destination'])->assertStatus(422);
        $this->refer($enc, [], $this->nurse)->assertForbidden();

        $cancelled = $this->encounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$cancelled}/cancel", ['reason' => 'Opened by mistake'])->assertOk();
        $this->refer($cancelled)->assertStatus(409)->assertJsonPath('error.code', 'encounter_cancelled');
    }

    public function test_an_internal_referral_is_answered_by_the_receiving_facility(): void
    {
        $enc = $this->encounter();
        $id = $this->refer($enc)->assertCreated()->json('data.id');

        // the receiving facility sees it in its incoming queue, with who the patient is but no encounter content
        $incoming = $this->as($this->doctor2)->getJson('/api/v1/referrals?direction=incoming')->assertOk()->json('data');
        $this->assertCount(1, $incoming);
        $this->assertSame($this->patient->mrn, $incoming[0]['patient']['mrn']);
        $this->assertArrayNotHasKey('reason', $incoming[0], 'Lists carry no clinical text.');
        $this->assertSame([], $this->as($this->doctor2)->getJson('/api/v1/referrals?direction=outgoing')->json('data'));
        $this->assertCount(1, $this->as($this->doctor)->getJson('/api/v1/referrals')->json('data'));
        $this->assertSame([], $this->as($this->doctor)->getJson('/api/v1/referrals?direction=incoming')->json('data'));
        $this->as($this->doctor2)->getJson("/api/v1/encounters/{$enc}")->assertNotFound();

        // it can read the referral itself (audited) but the sender cannot answer for it
        $this->as($this->doctor2)->getJson("/api/v1/referrals/{$id}")->assertOk()->assertJsonPath('data.reason', 'Uncontrolled hypertension, needs echo');
        $this->assertTrue(AuditLog::query()->where('action', 'referral.viewed')->where('entity_id', $id)->exists());
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'accepted'])->assertForbidden()->assertJsonPath('error.code', 'not_permitted');

        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'completed', 'outcome' => 'Seen already'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_transition');
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'accepted'])->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertNotNull(DB::table('referrals')->where('id', $id)->value('responded_at'));
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'completed'])->assertStatus(422)->assertJsonPath('error.code', 'outcome_required');
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Not ours to cancel'])->assertForbidden();
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'completed', 'outcome' => 'Echo normal; continue treatment'])->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertNotNull(DB::table('referrals')->where('id', $id)->value('closed_at'));
        $this->assertStringNotContainsString('Echo normal', (string) DB::table('referrals')->where('id', $id)->value('outcome'), 'The outcome is encrypted at rest.');
        $this->as($this->doctor)->getJson("/api/v1/referrals/{$id}")->assertOk()->assertJsonPath('data.outcome', 'Echo normal; continue treatment');
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Too late now'])->assertStatus(422);
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Too late now'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_transition');
        $this->assertTrue(AuditLog::query()->where('action', 'referral.completed')->where('entity_id', $id)->exists());
    }

    public function test_the_receiving_facility_can_decline_and_the_sender_can_cancel_with_reasons(): void
    {
        $enc = $this->encounter();
        $a = $this->refer($enc)->json('data.id');
        $b = $this->refer($enc, ['specialty' => 'nephrology'])->json('data.id');

        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$a}", ['status' => 'declined'])->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$a}", ['status' => 'declined', 'reason' => 'No cardiology cover this month'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->as($this->doctor2)->patchJson("/api/v1/referrals/{$a}", ['status' => 'accepted'])->assertStatus(422);

        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$b}", ['status' => 'cancelled', 'reason' => 'abc'])->assertStatus(422);
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$b}", ['status' => 'cancelled', 'reason' => 'Patient chose another hospital'])->assertOk();
        $this->assertSame('Patient chose another hospital', DB::table('referrals')->where('id', $b)->value('status_reason'));
        $this->assertCount(0, $this->as($this->doctor2)->getJson('/api/v1/referrals?direction=incoming&status=issued')->json('data'));
        $this->assertCount(1, $this->as($this->doctor2)->getJson('/api/v1/referrals?direction=incoming&status=declined')->json('data'));
    }

    public function test_the_sender_records_the_response_for_an_outside_provider(): void
    {
        $enc = $this->encounter();
        $id = $this->refer($enc, ['to_facility_id' => null, 'to_name' => 'Lagos Eye Clinic', 'specialty' => 'ophthalmology'])->json('data.id');
        $this->as($this->doctor2)->getJson("/api/v1/referrals/{$id}")->assertNotFound();
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'accepted'])->assertOk();
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'completed', 'outcome' => 'Cataract surgery booked'])->assertOk();
    }

    public function test_people_who_are_not_party_to_a_referral_cannot_see_or_change_it(): void
    {
        $f3 = $this->makeFacility($this->org, 'F3');
        $outsider = $this->member($this->org, 'Doctor', [$f3->id]);
        $id = $this->refer($this->encounter())->json('data.id');

        $this->as($outsider)->getJson("/api/v1/referrals/{$id}")->assertNotFound();
        $this->as($outsider)->getJson("/api/v1/referrals/{$id}/letter")->assertNotFound();
        $this->as($outsider)->patchJson("/api/v1/referrals/{$id}", ['status' => 'accepted'])->assertNotFound();
        $this->assertSame([], $this->as($outsider)->getJson('/api/v1/referrals?direction=incoming')->json('data'));
        $this->assertSame([], $this->as($outsider)->getJson("/api/v1/patients/{$this->patient->id}/referrals")->json('data'));
        $this->as($this->nurse)->getJson('/api/v1/referrals')->assertForbidden();
        $this->as($this->nurse)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Nurse trying'])->assertForbidden();

        $other = $this->makeOrg('Other Org', 'enterprise');
        $this->makeFacility($other, 'X1');
        $stranger = $this->member($other, 'Doctor', []);
        $this->as2($stranger, $other)->getJson("/api/v1/referrals/{$id}")->assertNotFound();
    }

    public function test_the_referral_letter_carries_active_diagnoses_and_the_reason(): void
    {
        $enc = $this->encounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $this->code('hypertension'), 'type' => 'confirmed', 'is_primary' => true])->assertCreated();
        $wrong = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['description' => 'Gout'])->json('data.id');
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$wrong}", ['status' => 'ruled_out'])->assertOk();
        $id = $this->refer($enc)->json('data.id');

        foreach ([$this->doctor, $this->doctor2] as $reader) {
            $letter = $this->as($reader)->getJson("/api/v1/referrals/{$id}/letter")->assertOk()->json('data');
            $this->assertSame('referral_letter', $letter['type']);
            $this->assertSame('RFL-000001', $letter['number']);
            $this->assertSame('General Hospital', $letter['from']['facility']);
            $this->assertSame('Cardiac Centre', $letter['to']['facility']);
            $this->assertSame('Uncontrolled hypertension, needs echo', $letter['reason']);
            $this->assertSame($this->patient->mrn, $letter['patient']['mrn']);
            $this->assertSame(['I10'], array_column($letter['diagnoses'], 'code'), 'Only active diagnoses are on the letter.');
        }
        $this->assertSame(2, AuditLog::query()->where('action', 'referral.letter_viewed')->where('entity_id', $id)->count());
    }

    public function test_a_patients_referrals_are_listed_without_clinical_text_within_facility_scope(): void
    {
        $this->refer($this->encounter());
        $mine = $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/referrals")->assertOk()->json('data');
        $this->assertCount(1, $mine);
        $this->assertArrayNotHasKey('reason', $mine[0]);
        $this->assertSame([], $this->as($this->doctor2)->getJson("/api/v1/patients/{$this->patient->id}/referrals")->json('data'));
    }

    private function as2($user, $org)
    {
        return $this->actingAsMember($user, $org);
    }
}
