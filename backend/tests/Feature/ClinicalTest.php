<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Clinical\Models\ClinicalNote;
use App\Modules\Clinical\Services\ClinicalNoteService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class ClinicalTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $doctor;

    private $nurse;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Clinical Org', 'professional');   // includes the nursing module
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(["type" => "data_sharing", "granted" => true, "granted_at" => now()]));   // referrals need the patient's consent to share
    }

    private function as($user, $org = null)
    {
        return $this->actingAsMember($user, $org ?? $this->org);
    }

    private function startEncounter($user = null, $patient = null): string
    {
        return $this->as($user ?? $this->doctor)->postJson('/api/v1/encounters', [
            'patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => $this->f1->id, 'type' => 'outpatient',
            'chief_complaint' => 'Persistent headache for three days', 'presenting_symptoms' => 'Photophobia',
        ])->assertCreated()->json('data.id');
    }

    private function writeNote(string $enc, string $content = 'S: headache. O: BP 150/95. A: HTN. P: review.', $user = null): string
    {
        return $this->as($user ?? $this->doctor)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'soap', 'content' => $content])->assertCreated()->json('data.id');
    }

    // ------------------------------------------------------------ encounters

    public function test_doctors_start_encounters_and_the_clinical_text_is_encrypted(): void
    {
        $res = $this->as($this->doctor)->postJson('/api/v1/encounters', [
            'patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'chief_complaint' => 'Secret complaint text',
        ])->assertCreated()->assertJsonPath('data.status', 'open');

        $this->assertSame($this->membershipId($this->org, $this->doctor), $res->json('data.attending_membership_id'));
        $this->assertStringNotContainsString('Secret complaint', (string) DB::table('encounters')->value('chief_complaint'));
    }

    public function test_only_clinical_staff_assigned_to_the_facility_can_start_encounters(): void
    {
        $reception = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $f2 = $this->makeFacility($this->org, 'F2');
        $payload = ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id];

        $this->as($reception)->postJson('/api/v1/encounters', $payload)->assertForbidden();
        $this->as($this->doctor)->postJson('/api/v1/encounters', ['facility_id' => $f2->id] + $payload)->assertNotFound();
        $inactive = $this->makePatient($this->org, $this->f1);
        $this->inTenant($this->org, fn () => $inactive->forceFill(['status' => 'inactive'])->save());
        $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $inactive->id] + $payload)->assertStatus(422)->assertJsonPath('error.code', 'patient_inactive');
    }

    public function test_lists_carry_metadata_only_and_reads_are_audited(): void
    {
        $enc = $this->startEncounter();

        $list = $this->as($this->nurse)->getJson('/api/v1/encounters')->assertOk();
        $this->assertStringNotContainsString('headache', $list->getContent(), 'No clinical text in lists.');
        $this->as($this->nurse)->getJson("/api/v1/encounters/{$enc}")->assertOk()->assertJsonPath('data.chief_complaint', 'Persistent headache for three days');
        $this->assertTrue(AuditLog::query()->where('action', 'encounter.viewed')->where('entity_id', $enc)->where('actor_user_id', $this->nurse->id)->exists());
    }

    public function test_hospital_administrators_cannot_read_clinical_content(): void
    {
        $enc = $this->startEncounter();
        $admin = $this->member($this->org, 'Hospital Administrator');

        $this->as($admin)->getJson("/api/v1/encounters/{$enc}")->assertForbidden();
        $this->as($admin)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'soap', 'content' => 'x'])->assertForbidden();
    }

    public function test_encounters_are_invisible_across_facilities_and_organizations(): void
    {
        $enc = $this->startEncounter();
        $f2 = $this->makeFacility($this->org, 'F2');
        $doctorF2 = $this->member($this->org, 'Doctor', [$f2->id]);
        $b = $this->makeOrg('Org B', 'professional');
        $fb = $this->makeFacility($b, 'FB');
        $doctorB = $this->member($b, 'Doctor', [$fb->id]);

        $this->as($doctorF2)->getJson("/api/v1/encounters/{$enc}")->assertNotFound();
        $this->as($doctorF2)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'soap', 'content' => 'x'])->assertNotFound();
        $this->as($doctorB, $b)->getJson("/api/v1/encounters/{$enc}")->assertNotFound();
        $this->assertSame([], $this->as($doctorF2)->getJson('/api/v1/encounters')->json('data'));
    }

    public function test_break_glass_reads_an_encounter_but_cannot_write(): void
    {
        $enc = $this->startEncounter();
        $f2 = $this->makeFacility($this->org, 'F2');
        $doctorF2 = $this->member($this->org, 'Doctor', [$f2->id]);

        $this->as($doctorF2)->postJson('/api/v1/break-glass', [
            'justification' => 'Patient transferred to our casualty unconscious, need prior records.', 'scope' => 'patient', 'scope_id' => $this->patient->id,
        ])->assertCreated();

        $this->as($doctorF2)->getJson("/api/v1/encounters/{$enc}")->assertOk()->assertJsonPath('data.access_mode', 'break_glass');
        $this->assertTrue(AuditLog::query()->where('action', 'encounter.viewed_break_glass')->exists());
        $this->as($doctorF2)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'soap', 'content' => 'x'])->assertForbidden();
        $this->as($doctorF2)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'X', 'dose' => '1', 'route' => 'oral', 'frequency' => 'daily']]])->assertForbidden();
    }

    public function test_completed_encounters_stop_accepting_new_documentation(): void
    {
        $enc = $this->startEncounter();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", [])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertOk()->assertJsonPath('data.status', 'completed');

        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'soap', 'content' => 'late'])->assertStatus(409)->assertJsonPath('error.code', 'encounter_closed');
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80])->assertStatus(409);
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertStatus(409);
    }

    // ------------------------------------------------------------ clinical notes

    public function test_note_lifecycle_draft_sign_amend_keeps_every_version(): void
    {
        $enc = $this->startEncounter();
        $note = $this->writeNote($enc, 'Draft one');

        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/versions", ['content' => 'Draft two', 'base_version_no' => 1])->assertOk()->assertJsonPath('data.latest_version_no', 2);
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/sign")->assertOk()->assertJsonPath('data.signed', true);

        // Signed: no more silent edits.
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/versions", ['content' => 'sneaky', 'base_version_no' => 2])->assertStatus(409)->assertJsonPath('error.code', 'note_signed');
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/sign")->assertStatus(409);

        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/amend", ['content' => 'Corrected text', 'reason' => 'x'])->assertStatus(422);   // reason too short
        $res = $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/amend", ['content' => 'Corrected text', 'reason' => 'Wrong drug dose recorded in the plan'])->assertOk();

        $res->assertJsonPath('data.content', 'Corrected text')->assertJsonPath('data.latest_version_no', 3)->assertJsonPath('data.chain.valid', true);
        $versions = $res->json('data.versions');
        $this->assertSame(['Draft one', 'Draft two', 'Corrected text'], array_column($versions, 'content'), 'Original text must remain on record.');
        $this->assertSame(['draft', 'draft', 'amendment'], array_column($versions, 'kind'));
        $this->assertNotNull($versions[1]['signed_at']);
        $this->assertNotNull($versions[2]['signed_at'], 'An amendment is signed by its author.');
        $this->assertCount(1, $res->json('data.amendments'));

        $this->assertSame('Wrong drug dose recorded in the plan', AuditLog::query()->where('action', 'clinical_note.amended')->value('justification'));
        $this->assertTrue(AuditLog::query()->where('action', 'clinical_note.signed')->exists());
    }

    public function test_a_stale_edit_is_refused_instead_of_overwriting(): void
    {
        $note = $this->writeNote($this->startEncounter());
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/versions", ['content' => 'Edit A', 'base_version_no' => 1])->assertOk();

        // A second session that still has version 1 open tries to save.
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/versions", ['content' => 'Edit B', 'base_version_no' => 1])
            ->assertStatus(409)->assertJsonPath('error.code', 'stale_version')->assertJsonPath('error.details.current_version_no', 2);

        $this->assertSame('Edit A', $this->as($this->doctor)->getJson("/api/v1/clinical-notes/{$note}")->json('data.content'));
    }

    public function test_only_the_author_can_revise_or_sign_and_amendment_needs_a_signed_note(): void
    {
        $enc = $this->startEncounter();
        $note = $this->writeNote($enc);
        $colleague = $this->member($this->org, 'Doctor', [$this->f1->id]);

        $this->as($colleague)->postJson("/api/v1/clinical-notes/{$note}/versions", ['content' => 'x', 'base_version_no' => 1])->assertStatus(403)->assertJsonPath('error.code', 'not_author');
        $this->as($colleague)->postJson("/api/v1/clinical-notes/{$note}/sign")->assertStatus(403);
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/amend", ['content' => 'x', 'reason' => 'Trying to amend a draft'])->assertStatus(409)->assertJsonPath('error.code', 'not_signed');

        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/sign")->assertOk();
        $this->as($colleague)->postJson("/api/v1/clinical-notes/{$note}/amend", ['content' => 'Colleague correction', 'reason' => 'Lab value transposed in the note'])->assertOk();
        $this->assertTrue(AuditLog::query()->where('action', 'clinical_note.amended')->where('actor_user_id', $colleague->id)->exists());
    }

    public function test_signed_notes_can_still_be_amended_after_the_encounter_closes(): void
    {
        $enc = $this->startEncounter();
        $note = $this->writeNote($enc);
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/sign")->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertOk();

        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/amend", ['content' => 'Late correction', 'reason' => 'Allergy history was missing'])->assertOk();
    }

    public function test_the_database_refuses_to_rewrite_note_history(): void
    {
        $note = $this->writeNote($this->startEncounter());
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/sign")->assertOk();
        $versionId = DB::table('clinical_note_versions')->where('note_id', $note)->value('id');

        foreach ([
            fn () => DB::table('clinical_note_versions')->where('id', $versionId)->update(['content' => 'tampered']),
            fn () => DB::table('clinical_note_versions')->where('id', $versionId)->delete(),
            fn () => DB::table('clinical_note_signatures')->where('version_id', $versionId)->delete(),
            fn () => DB::table('clinical_note_signatures')->where('version_id', $versionId)->update(['signed_by' => 999]),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database allowed clinical history to be rewritten.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    public function test_note_content_is_encrypted_and_the_hash_chain_verifies(): void
    {
        $note = $this->writeNote($this->startEncounter(), 'Highly confidential assessment');
        $this->as($this->doctor)->postJson("/api/v1/clinical-notes/{$note}/versions", ['content' => 'More confidential text', 'base_version_no' => 1])->assertOk();

        $this->assertStringNotContainsString('confidential', DB::table('clinical_note_versions')->pluck('content')->implode(' '));
        $this->assertTrue($this->inTenant($this->org, fn () => app(ClinicalNoteService::class)->verifyChain(ClinicalNote::query()->find($note)))['valid']);
        $this->assertStringNotContainsString('confidential', AuditLog::query()->get()->map(fn ($l) => $l->getRawOriginal('changes'))->implode(' '), 'Note text must never reach the audit log.');
    }

    public function test_nurses_write_nursing_notes_but_not_medical_notes(): void
    {
        $enc = $this->startEncounter();

        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'soap', 'content' => 'x'])->assertForbidden();
        $id = $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/notes", ['type' => 'nursing', 'content' => 'Patient comfortable, fluids encouraged.'])->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/clinical-notes/{$id}/sign")->assertOk();
    }

    // ------------------------------------------------------------ vital signs

    public function test_vital_signs_are_recorded_with_bmi_and_implausible_values_are_rejected(): void
    {
        $enc = $this->startEncounter();

        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", [
            'temperature_c' => 37.2, 'pulse_bpm' => 78, 'systolic_mmhg' => 120, 'diastolic_mmhg' => 80, 'spo2_percent' => 98, 'weight_kg' => 70, 'height_cm' => 175,
        ])->assertCreated()->assertJsonPath('data.bmi', 22.9);

        foreach ([['pulse_bpm' => 720], ['systolic_mmhg' => 90, 'diastolic_mmhg' => 95], ['spo2_percent' => 120], ['temperature_c' => 4], ['systolic_mmhg' => 120], []] as $bad) {
            $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", $bad)->assertStatus(422);
        }
        $reception = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $this->as($reception)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80])->assertForbidden();
    }

    public function test_wrong_readings_are_marked_in_error_not_deleted(): void
    {
        $enc = $this->startEncounter();
        $id = $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80])->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 82])->assertCreated();

        $this->as($this->nurse)->postJson("/api/v1/vital-signs/{$id}/entered-in-error", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/vital-signs/{$id}/entered-in-error", ['reason' => 'Wrong patient'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/vital-signs/{$id}/entered-in-error", ['reason' => 'Wrong patient'])->assertStatus(422);

        $this->assertCount(1, $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/vital-signs")->json('data'));
        $this->assertSame(1, DB::table('vital_signs')->where('entered_in_error', true)->count(), 'The row is kept for the record.');
    }

    // ------------------------------------------------------------ diagnoses

    public function test_diagnoses_use_the_catalogue_or_free_text_and_one_is_primary(): void
    {
        $enc = $this->startEncounter();
        $search = $this->as($this->doctor)->getJson('/api/v1/diagnoses?q=hypertension')->assertOk()->json('data');
        $this->assertSame('I10', $search[0]['code']);

        $first = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $search[0]['id'], 'type' => 'confirmed', 'is_primary' => true])
            ->assertCreated()->assertJsonPath('data.code', 'I10')->json('data.id');
        $second = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['description' => 'Tension-type headache', 'is_primary' => true])
            ->assertCreated()->assertJsonPath('data.code', null)->json('data.id');

        $this->assertSame(0, (int) DB::table('encounter_diagnoses')->where('id', $first)->value('is_primary'));
        $this->assertSame(1, (int) DB::table('encounter_diagnoses')->where('id', $second)->value('is_primary'));
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$second}", ['status' => 'ruled_out'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['description' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------ prescriptions

    private function rx(string $enc, string $drug = 'Paracetamol', array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", [
            'items' => [['medication_name' => $drug, 'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'three times daily', 'duration_days' => 5, 'quantity' => 15]],
        ] + $extra);
    }

    public function test_doctors_prescribe_and_nurses_cannot(): void
    {
        $enc = $this->startEncounter();

        $this->rx($enc)->assertCreated()->assertJsonPath('data.status', 'issued')->assertJsonCount(1, 'data.items');
        $this->rx($enc, 'Paracetamol', [], $this->nurse)->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'X', 'dose' => '1', 'route' => 'telepathy', 'frequency' => 'daily']]])->assertStatus(422);
    }

    public function test_a_recorded_allergy_blocks_prescribing_until_the_doctor_gives_a_reason(): void
    {
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Penicillin', 'severity' => 'life_threatening']));
        $enc = $this->startEncounter();

        $blocked = $this->rx($enc, 'Penicillin V')->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $this->assertSame('Penicillin', $blocked->json('error.details.conflicts.0.allergen'));
        $this->assertSame(0, DB::table('prescriptions')->count(), 'Nothing is saved when blocked.');

        $this->rx($enc, 'Penicillin V', ['allergy_override_reason' => 'too short'])->assertStatus(409);
        $id = $this->rx($enc, 'Penicillin V', ['allergy_override_reason' => 'Allergy history unreliable; supervised test dose planned.'])->assertCreated()->json('data.id');

        $this->assertNotNull(DB::table('prescriptions')->where('id', $id)->value('allergy_override_reason'));
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.allergy_override')->where('entity_id', $id)->exists());
        $this->rx($enc, 'Paracetamol')->assertCreated();   // unrelated drug is unaffected
    }

    public function test_only_the_prescriber_can_cancel_and_only_once(): void
    {
        $enc = $this->startEncounter();
        $id = $this->rx($enc)->json('data.id');
        $colleague = $this->member($this->org, 'Doctor', [$this->f1->id]);

        $this->as($colleague)->postJson("/api/v1/prescriptions/{$id}/cancel", ['reason' => 'Not my patient'])->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$id}/cancel", ['reason' => 'Duplicate order'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$id}/cancel", ['reason' => 'Duplicate order'])->assertStatus(422);
    }

    public function test_prescriptions_are_scoped_to_the_facility(): void
    {
        $enc = $this->startEncounter();
        $id = $this->rx($enc)->json('data.id');
        $f2 = $this->makeFacility($this->org, 'F2');
        $pharmacistF1 = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $pharmacistF2 = $this->member($this->org, 'Pharmacist', [$f2->id]);

        $this->as($pharmacistF1)->getJson("/api/v1/prescriptions/{$id}")->assertOk();
        $this->as($pharmacistF2)->getJson("/api/v1/prescriptions/{$id}")->assertNotFound();
        $this->assertCount(1, $this->as($pharmacistF1)->getJson("/api/v1/patients/{$this->patient->id}/prescriptions")->json('data'));
        $this->assertSame([], $this->as($pharmacistF2)->getJson("/api/v1/patients/{$this->patient->id}/prescriptions")->json('data'));
    }

    public function test_referrals_can_be_issued_and_progressed(): void
    {
        $enc = $this->startEncounter();
        $id = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/referrals", [
            'to_name' => 'University Teaching Hospital - Cardiology', 'specialty' => 'cardiology', 'urgency' => 'urgent', 'reason' => 'Uncontrolled hypertension',
        ])->assertCreated()->json('data.id');

        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'accepted'])->assertOk();
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'completed', 'outcome' => 'Seen; started on treatment'])->assertOk();
        $this->as($this->doctor)->patchJson("/api/v1/referrals/{$id}", ['status' => 'cancelled', 'reason' => 'Changed my mind'])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/referrals", ['reason' => 'No destination'])->assertStatus(422);
    }

    // ------------------------------------------------------------ nursing

    public function test_care_plans_and_tasks(): void
    {
        $enc = $this->startEncounter();
        $plan = $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/care-plans", ['title' => 'Falls prevention', 'goals' => 'No falls during stay'])->assertCreated()->json('data.id');
        $task = $this->as($this->nurse)->postJson("/api/v1/care-plans/{$plan}/tasks", ['description' => 'Hourly rounding', 'due_at' => now()->addHour()->toIso8601String()])->assertCreated()->json('data.id');

        $this->as($this->nurse)->postJson("/api/v1/care-plan-tasks/{$task}/finish", ['status' => 'done'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/care-plan-tasks/{$task}/finish", ['status' => 'done'])->assertStatus(422);
        $plans = $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/care-plans")->assertOk()->json('data');
        $this->assertSame('done', $plans[0]['tasks'][0]['status']);
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->postJson("/api/v1/encounters/{$enc}/care-plans", ['title' => 'x'])->assertForbidden();
    }

    public function test_nursing_endpoints_need_the_nursing_module(): void
    {
        $starter = $this->makeOrg('Starter Org', 'starter');
        $f = $this->makeFacility($starter, 'S1');
        $nurse = $this->member($starter, 'Nurse', [$f->id]);
        $patient = $this->makePatient($starter, $f);

        $this->as($nurse, $starter)->getJson("/api/v1/patients/{$patient->id}/care-plans")->assertForbidden()->assertJsonPath('error.code', 'module_not_enabled');
    }

    public function test_handovers_are_append_only(): void
    {
        $enc = $this->startEncounter();
        $id = $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/handovers", ['summary' => 'Stable overnight, IV site clean, awaiting review.'])->assertCreated()->json('data.id');

        $this->assertStringNotContainsString('Stable overnight', (string) DB::table('nursing_handovers')->value('summary'));
        $this->expectException(QueryException::class);
        DB::table('nursing_handovers')->where('id', $id)->update(['from_user_id' => 1]);
    }

    public function test_medication_administration_rules_and_corrections(): void
    {
        $enc = $this->startEncounter();
        $rx = $this->rx($enc)->json('data');
        $item = $rx['items'][0]['id'];
        $witness = $this->member($this->org, 'Nurse', [$this->f1->id]);

        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given'])->assertStatus(422);           // dose required
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'held'])->assertStatus(422);            // reason required
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given', 'dose_given' => '500 mg',
            'witness_membership_id' => $this->membershipId($this->org, $this->nurse), 'witness_password' => self::PASSWORD])->assertStatus(422)->assertJsonPath('error.code', 'invalid_witness');   // self-witness
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given', 'dose_given' => '500 mg',
            'witness_membership_id' => $this->membershipId($this->org, $witness)])->assertStatus(422);                                                                                     // naming somebody is not enough
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given', 'dose_given' => '500 mg',
            'witness_membership_id' => $this->membershipId($this->org, $witness), 'witness_password' => 'not-theirs'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_witness');
        $this->assertTrue(\App\Modules\Audit\Models\AuditLog::query()->where('action', 'medicine.witness_failed')->where('entity_id', $witness->public_id)->exists());
        $this->assertSame(0, DB::table('medication_administrations')->count());
        $entry = $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given', 'dose_given' => '5000 mg',
            'witness_membership_id' => $this->membershipId($this->org, $witness), 'witness_password' => self::PASSWORD])->assertCreated()->json('data.id');   // a wrong dose recorded

        // The wrong entry is corrected by a NEW entry; the original stays.
        $this->as($this->nurse)->postJson("/api/v1/medication-administrations/{$entry}/correct", ['status' => 'given', 'dose_given' => '500 mg'])->assertStatus(422);   // a reason is always required
        $fix = $this->as($this->nurse)->postJson("/api/v1/medication-administrations/{$entry}/correct", ['status' => 'given', 'dose_given' => '500 mg', 'reason' => 'Wrong dose charted, corrected'])->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/medication-administrations/{$entry}/correct", ['status' => 'given', 'dose_given' => '500 mg', 'reason' => 'Second attempt to correct'])->assertStatus(409);

        $mar = collect($this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/mar")->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($mar[$entry]['superseded']);
        $this->assertFalse($mar[$fix]['superseded']);
        $this->assertSame($entry, $mar[$fix]['corrects_id']);

        try {
            DB::table('medication_administrations')->where('id', $entry)->update(['dose_given' => '1 mg']);
            $this->fail('MAR rows must be immutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$rx['id']}/cancel", ['reason' => 'Stopped by consultant'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given', 'dose_given' => '500 mg'])->assertStatus(409)->assertJsonPath('error.code', 'prescription_not_active');
    }

    public function test_a_dose_somebody_just_recorded_is_not_recorded_twice(): void
    {
        $item = $this->rx($this->startEncounter())->json('data.items.0.id');
        $dose = ['status' => 'given', 'dose_given' => '500 mg', 'entries_seen' => 0];
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", $dose)->assertCreated();

        $colleague = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->as($colleague)->postJson("/api/v1/prescription-items/{$item}/administrations", $dose)->assertStatus(409)->assertJsonPath('error.code', 'chart_changed');
        $this->assertSame(1, DB::table('medication_administrations')->count());
        $this->as($colleague)->postJson("/api/v1/prescription-items/{$item}/administrations", ['entries_seen' => 1] + $dose)->assertCreated();       // having seen it, they may
        $this->as($colleague)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'held', 'reason' => 'Asleep'])->assertCreated();   // older apps do not send the count
    }

    public function test_a_controlled_medicine_needs_a_witness_or_a_written_reason(): void
    {
        $drug = $this->inTenant($this->org, fn () => \App\Modules\Pharmacy\Models\Medication::query()->create(['code' => 'MOR10', 'generic_name' => 'Morphine', 'form' => 'injection', 'strength' => '10 mg/ml', 'is_controlled' => true,
            'inventory_item_id' => \App\Modules\Inventory\Models\InventoryItem::query()->create(['code' => 'MOR10', 'name' => 'Morphine', 'type' => 'medication', 'unit' => 'ampoule'])->id]));
        $enc = $this->startEncounter();
        $item = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_id' => $drug->id, 'medication_name' => 'Morphine', 'dose' => '5 mg', 'route' => 'iv', 'frequency' => 'when in pain', 'duration_days' => 2, 'quantity' => 6]]])
            ->assertCreated()->json('data.items.0.id');
        $url = "/api/v1/prescription-items/{$item}/administrations";
        $witness = $this->member($this->org, 'Nurse', [$this->f1->id]);

        $this->as($this->nurse)->postJson($url, ['status' => 'given', 'dose_given' => '5 mg'])->assertStatus(422)->assertJsonPath('error.code', 'witness_or_reason');
        $alone = $this->as($this->nurse)->postJson($url, ['status' => 'given', 'dose_given' => '5 mg', 'reason' => 'Alone on the ward at night'])->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson($url, ['status' => 'refused', 'reason' => 'Pain has gone'])->assertCreated();                              // nothing was given, so nobody has to watch
        $this->as($this->nurse)->postJson($url, ['status' => 'given', 'dose_given' => '5 mg', 'witness_membership_id' => $this->membershipId($this->org, $witness), 'witness_password' => self::PASSWORD])
            ->assertCreated()->assertJsonPath('data.witnessed_by', $witness->id)->assertJsonMissing([self::PASSWORD]);
        $this->assertNull(DB::table('medication_administrations')->where('id', $alone)->value('witnessed_by'));

        // The list to choose from: others who may record medicines here, by name, and never yourself.
        $people = $this->as($this->nurse)->getJson("/api/v1/medication-administrations/witnesses?facility_id={$this->f1->id}")->assertOk()->json('data');
        $this->assertContains($this->membershipId($this->org, $witness), array_column($people, 'membership_id'));
        $this->assertNotContains($this->membershipId($this->org, $this->nurse), array_column($people, 'membership_id'));
        $this->assertNotContains($this->membershipId($this->org, $this->doctor), array_column($people, 'membership_id'));
        $this->as($this->doctor)->getJson("/api/v1/medication-administrations/witnesses?facility_id={$this->f1->id}")->assertForbidden();

        // Somebody whose account was switched off cannot confirm anything, although their password is still theirs.
        DB::table('users')->where('id', $witness->id)->update(['status' => 'suspended']);
        $this->as($this->nurse)->postJson($url, ['status' => 'given', 'dose_given' => '5 mg', 'witness_membership_id' => $this->membershipId($this->org, $witness), 'witness_password' => self::PASSWORD])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_witness');
    }

    // ------------------------------------------------------------ integrity

    public function test_the_database_rejects_an_encounter_for_another_tenants_patient(): void
    {
        $b = $this->makeOrg('Org B');
        $patientB = $this->makePatient($b, $this->makeFacility($b, 'FB'));

        $this->expectException(QueryException::class);
        DB::table('encounters')->insert([
            'id' => (string) Str::ulid(), 'organization_id' => $this->org->id, 'facility_id' => $this->f1->id, 'patient_id' => $patientB->id,
            'type' => 'outpatient', 'status' => 'open', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------ review findings

    public function test_nursing_data_is_not_returned_across_facilities(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');
        $doctorF2 = $this->member($this->org, 'Doctor', [$f2->id]);
        $nurseF2 = $this->member($this->org, 'Nurse', [$f2->id]);

        // The same patient is treated at F1 and at F2.
        $enc1 = $this->startEncounter();
        $rx1 = $this->rx($enc1)->json('data');
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$rx1['items'][0]['id']}/administrations", ['status' => 'given', 'dose_given' => '500 mg'])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc1}/care-plans", ['title' => 'F1 plan'])->assertCreated();

        $enc2 = $this->as($doctorF2)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $f2->id])->json('data.id');
        $rx2 = $this->as($doctorF2)->postJson("/api/v1/encounters/{$enc2}/prescriptions", ['items' => [['medication_name' => 'Ibuprofen', 'dose' => '400 mg', 'route' => 'oral', 'frequency' => 'bd']]])->json('data');
        $this->as($nurseF2)->postJson("/api/v1/prescription-items/{$rx2['items'][0]['id']}/administrations", ['status' => 'given', 'dose_given' => '400 mg'])->assertCreated();
        $this->as($nurseF2)->postJson("/api/v1/encounters/{$enc2}/care-plans", ['title' => 'F2 plan'])->assertCreated();

        $mar = $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/mar")->assertOk()->json('data');
        $this->assertCount(1, $mar);
        $this->assertSame('500 mg', $mar[0]['dose_given']);
        $plans = $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/care-plans")->assertOk()->json('data');
        $this->assertSame(['F1 plan'], array_column($plans, 'title'));

        // An organization-wide reader sees both.
        $director = $this->member($this->org, 'Medical Director');
        $this->assertCount(2, $this->as($director)->getJson("/api/v1/patients/{$this->patient->id}/mar")->json('data'));
        $this->assertCount(2, $this->as($director)->getJson("/api/v1/patients/{$this->patient->id}/care-plans")->json('data'));
    }

    public function test_people_named_on_a_record_must_work_at_the_encounters_facility(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');
        $elsewhere = $this->member($this->org, 'Nurse', [$f2->id]);
        $reception = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $enc = $this->startEncounter();

        $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id,
            'attending_membership_id' => $this->membershipId($this->org, $elsewhere)])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/handovers", ['summary' => 'Stable, for review in the morning.',
            'to_membership_id' => $this->membershipId($this->org, $elsewhere)])->assertStatus(422);

        $item = $this->rx($enc)->json('data.items.0.id');
        $dose = ['status' => 'given', 'dose_given' => '500 mg', 'witness_password' => self::PASSWORD];
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", $dose + ['witness_membership_id' => $this->membershipId($this->org, $elsewhere)])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", $dose + ['witness_membership_id' => $this->membershipId($this->org, $reception)])->assertStatus(422);   // not clinical
        $colleague = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", $dose + ['witness_membership_id' => $this->membershipId($this->org, $colleague)])->assertCreated();
    }

    public function test_vital_sign_timestamps_default_sensibly_and_cannot_be_far_back_dated(): void
    {
        $enc = $this->startEncounter();

        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80, 'recorded_at' => null])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80, 'recorded_at' => now()->subHours(3)->toIso8601String()])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/vital-signs", ['pulse_bpm' => 80, 'recorded_at' => now()->subDays(30)->toIso8601String()])->assertStatus(422);
    }

    public function test_allergy_overrides_are_audited_without_copying_allergy_details(): void
    {
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Sulfonamide', 'severity' => 'severe']));
        $enc = $this->startEncounter();
        $this->rx($enc, 'Sulfamethoxazole sulfonamide', ['allergy_override_reason' => 'Documented tolerance after specialist review.'])->assertCreated();

        $log = AuditLog::query()->where('action', 'prescription.allergy_override')->firstOrFail();
        $this->assertSame(1, $log->decodedChanges()['conflict_count']);
        $this->assertStringNotContainsString('Sulfonamide', $log->getRawOriginal('changes'));
    }
}
