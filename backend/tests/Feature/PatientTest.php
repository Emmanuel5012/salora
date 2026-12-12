<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\AccessGrant;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class PatientTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    private function payload(array $override = [], $facility = null): array
    {
        return array_merge([
            'first_name' => 'Chidi', 'last_name' => 'Eze', 'date_of_birth' => '1985-03-02', 'sex' => 'male',
            'registered_facility_id' => $facility?->id,
        ], $override);
    }

    public function test_registration_assigns_sequential_mrns_and_stores_identifiers_encrypted(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $reception = $this->member($org, 'Receptionist', [$f->id]);

        $first = $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload([
            'phone' => '08031234567', 'identifiers' => [['type' => 'national_id', 'value' => '12345678901']],
            'address' => ['line' => '1 Marina', 'city' => 'Lagos'], 'next_of_kin' => ['name' => 'Ngozi Eze', 'relationship' => 'spouse', 'phone' => '08039999999'],
        ], $f))->assertCreated();
        $second = $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload(['first_name' => 'Bola', 'last_name' => 'Adeyemi'], $f))->assertCreated();

        $this->assertSame('MRN-0000001', $first->json('data.mrn'));
        $this->assertSame('MRN-0000002', $second->json('data.mrn'));
        $raw = DB::table('patient_identifiers')->first();
        $this->assertStringNotContainsString('12345678901', $raw->value, 'Identifiers must be encrypted at rest.');
        $this->assertSame(64, strlen($raw->value_hash));
        $this->assertCount(2, $first->json('data.contacts'));
    }

    public function test_identifiers_are_masked_for_roles_without_permission(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $patient = $this->makePatient($org, $f, ['identifiers' => [['type' => 'national_id', 'value' => '12345678901']]]);
        $doctor = $this->member($org, 'Doctor', [$f->id]);
        $reception = $this->member($org, 'Receptionist', [$f->id]);

        $masked = $this->actingAsMember($doctor, $org)->getJson("/api/v1/patients/{$patient->id}")->assertOk()->json('data.identifiers.0.value');
        $this->assertSame('*******8901', $masked);
        $clear = $this->actingAsMember($reception, $org)->getJson("/api/v1/patients/{$patient->id}")->json('data.identifiers.0.value');
        $this->assertSame('12345678901', $clear);
    }

    public function test_possible_duplicates_block_until_the_registrar_confirms(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $reception = $this->member($org, 'Receptionist', [$f->id]);
        $this->makePatient($org, $f, ['first_name' => 'Chidi', 'last_name' => 'Eze', 'date_of_birth' => '1985-03-02']);

        $res = $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload([], $f))
            ->assertStatus(409)->assertJsonPath('error.code', 'possible_duplicates');
        $this->assertGreaterThanOrEqual(80, $res->json('error.details.candidates.0.score'));

        $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload(['confirm_not_duplicate' => true], $f))->assertCreated();
    }

    public function test_a_matching_identifier_can_never_be_overridden(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $reception = $this->member($org, 'Receptionist', [$f->id]);
        $this->makePatient($org, $f, ['identifiers' => [['type' => 'national_id', 'value' => 'NIN-998877']]]);

        $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload([
            'first_name' => 'Totally', 'last_name' => 'Different', 'date_of_birth' => '1970-01-01',
            'identifiers' => [['type' => 'national_id', 'value' => 'nin-998877']], 'confirm_not_duplicate' => true,
        ], $f))->assertStatus(409)->assertJsonPath('error.code', 'patient_already_exists');
    }

    public function test_phone_formats_are_treated_as_the_same_number(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $reception = $this->member($org, 'Receptionist', [$f->id]);
        $this->makePatient($org, $f, ['first_name' => 'Kemi', 'last_name' => 'Bello', 'date_of_birth' => '2000-02-02', 'phone' => '0803 123 4567']);

        $res = $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload([
            'first_name' => 'Kemisola', 'last_name' => 'Other', 'date_of_birth' => '2000-02-02', 'phone' => '+234 803 123 4567',
        ], $f))->assertStatus(409);
        $this->assertContains('same phone and date of birth', $res->json('error.details.candidates.0.reasons'));
    }

    public function test_search_by_name_mrn_phone_and_identifier(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $reception = $this->member($org, 'Receptionist', [$f->id]);
        $p = $this->makePatient($org, $f, ['first_name' => 'Folake', 'last_name' => 'Adebayo', 'phone' => '08055550000',
            'identifiers' => [['type' => 'national_id', 'value' => '55566677788']]]);
        $this->makePatient($org, $f, ['first_name' => 'Someone', 'last_name' => 'Else', 'date_of_birth' => '1960-01-01']);

        foreach (['adebayo', 'folake adeb', $p->mrn, '0805 555 0000', '+2348055550000', '55566677788'] as $q) {
            $ids = collect($this->actingAsMember($reception, $org)->getJson('/api/v1/patients?q='.urlencode($q))->assertOk()->json('data'))->pluck('id');
            $this->assertEquals([$p->id], $ids->all(), "Search by '{$q}' should find exactly the patient.");
        }
    }

    public function test_patients_are_isolated_between_organizations(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $fa = $this->makeFacility($a, 'FA');
        $fb = $this->makeFacility($b, 'FB');
        $patient = $this->makePatient($a, $fa, ['identifiers' => [['type' => 'national_id', 'value' => '111222333444']]]);
        $receptionB = $this->member($b, 'Receptionist', [$fb->id]);

        $this->actingAsMember($receptionB, $b)->getJson("/api/v1/patients/{$patient->id}")->assertNotFound();
        $this->assertSame([], $this->actingAsMember($receptionB, $b)->getJson('/api/v1/patients?q=111222333444')->json('data'));
        // The same identifier in another hospital is a different person-record: no cross-tenant duplicate detection.
        $this->actingAsMember($receptionB, $b)->postJson('/api/v1/patients', $this->payload(['identifiers' => [['type' => 'national_id', 'value' => '111222333444']]], $fb))->assertCreated();
    }

    public function test_a_registrar_cannot_register_at_a_facility_they_are_not_assigned_to(): void
    {
        $org = $this->makeOrg();
        $f1 = $this->makeFacility($org, 'F1');
        $f2 = $this->makeFacility($org, 'F2');
        $reception = $this->member($org, 'Receptionist', [$f1->id]);

        $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload([], $f2))->assertNotFound();
    }

    public function test_role_permissions_for_patient_data(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $patient = $this->makePatient($org, $f);
        $nurse = $this->member($org, 'Nurse', [$f->id]);
        $reception = $this->member($org, 'Receptionist', [$f->id]);

        $this->actingAsMember($nurse, $org)->postJson('/api/v1/patients', $this->payload([], $f))->assertForbidden();
        $this->actingAsMember($reception, $org)->getJson("/api/v1/patients/{$patient->id}/medical-history")->assertForbidden();
        $this->actingAsMember($reception, $org)->postJson("/api/v1/patients/{$patient->id}/allergies", ['allergen' => 'Penicillin'])->assertForbidden();
        $this->actingAsMember($nurse, $org)->postJson("/api/v1/patients/{$patient->id}/merge", ['source_patient_id' => 'x', 'reason' => 'duplicate record found'])->assertForbidden();
    }

    public function test_updates_cannot_move_a_patient_to_another_facility_or_change_the_phone_index(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $patient = $this->makePatient($org, $f);
        $reception = $this->member($org, 'Receptionist', [$f->id]);

        $this->actingAsMember($reception, $org)->patchJson("/api/v1/patients/{$patient->id}", ['registered_facility_id' => 'x'])->assertStatus(422);
        $this->actingAsMember($reception, $org)->patchJson("/api/v1/patients/{$patient->id}", ['last_name' => 'Newname'])->assertOk();
        $this->assertStringStartsWith('newname', $this->inTenant($org, fn () => Patient::query()->find($patient->id)->search_name));
    }

    public function test_audit_trail_records_access_without_copying_patient_data(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $reception = $this->member($org, 'Receptionist', [$f->id]);

        $id = $this->actingAsMember($reception, $org)->postJson('/api/v1/patients', $this->payload(['first_name' => 'Zainab', 'last_name' => 'Yakubu'], $f))->json('data.id');
        $this->actingAsMember($reception, $org)->getJson("/api/v1/patients/{$id}")->assertOk();

        $this->assertTrue(AuditLog::query()->where('action', 'patient.viewed')->where('entity_id', $id)->where('actor_user_id', $reception->id)->exists());
        $all = AuditLog::query()->where('chain_key', $org->id)->get()->map(fn ($l) => $l->getRawOriginal('changes'))->implode(' ');
        $this->assertStringNotContainsString('Zainab', $all);
        $this->assertStringNotContainsString('Yakubu', $all);
    }

    public function test_merge_moves_records_marks_the_source_and_is_audited(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $keep = $this->makePatient($org, $f, ['first_name' => 'Ife', 'last_name' => 'Ojo']);
        $dup = $this->makePatient($org, $f, ['first_name' => 'Ife', 'last_name' => 'Ojo', 'date_of_birth' => '1991-01-01',
            'identifiers' => [['type' => 'nhis', 'value' => 'NHIS-1']], 'phone' => '08070001111']);
        $this->inTenant($org, fn () => $dup->allergies()->create(['allergen' => 'Peanuts']));
        $admin = $this->member($org, 'Hospital Administrator');

        $res = $this->actingAsMember($admin, $org)->postJson("/api/v1/patients/{$keep->id}/merge", [
            'source_patient_id' => $dup->id, 'reason' => 'Same person registered twice at the front desk',
        ])->assertOk();

        $this->assertSame(1, $res->json('data.moved_counts.patient_allergies'));
        $this->assertSame('merged', $this->inTenant($org, fn () => Patient::query()->find($dup->id)->status));
        $this->assertSame($keep->id, $this->inTenant($org, fn () => Patient::query()->find($dup->id)->merged_into_id));
        $this->assertSame(1, DB::table('patient_allergies')->where('patient_id', $keep->id)->count());
        $this->assertSame(1, DB::table('patient_identifiers')->where('patient_id', $keep->id)->count(), 'The identifier moves to the survivor.');
        $this->assertTrue(AuditLog::query()->where('action', 'patient.merged')->where('entity_id', $keep->id)->exists());
        $this->assertSame(1, DB::table('patient_merge_history')->count());

        // Merged records disappear from search, cannot be edited, and cannot be merged again.
        $this->assertSame([], $this->actingAsMember($admin, $org)->getJson('/api/v1/patients?q='.$dup->mrn)->json('data'));
        $this->actingAsMember($admin, $org)->patchJson("/api/v1/patients/{$dup->id}", ['first_name' => 'X'])->assertStatus(422);
        $this->actingAsMember($admin, $org)->postJson("/api/v1/patients/{$keep->id}/merge", ['source_patient_id' => $dup->id, 'reason' => 'trying again later'])->assertStatus(422);
    }

    public function test_a_patient_cannot_be_merged_into_a_patient_of_another_organization(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $pa = $this->makePatient($a, $this->makeFacility($a, 'FA'));
        $pb = $this->makePatient($b, $this->makeFacility($b, 'FB'));
        $adminA = $this->member($a, 'Hospital Administrator');

        $this->actingAsMember($adminA, $a)->postJson("/api/v1/patients/{$pa->id}/merge", ['source_patient_id' => $pb->id, 'reason' => 'attempted cross-tenant merge'])->assertNotFound();
    }

    public function test_clinical_history_requires_a_care_relationship(): void
    {
        $org = $this->makeOrg();
        $f1 = $this->makeFacility($org, 'F1');
        $f2 = $this->makeFacility($org, 'F2');
        $patientAtF2 = $this->makePatient($org, $f2);
        $doctorAtF1 = $this->member($org, 'Doctor', [$f1->id]);
        $this->inTenant($org, fn () => $patientAtF2->allergies()->create(['allergen' => 'Latex', 'severity' => 'severe']));

        // Demographics are shared across the organization, clinical data is not.
        $this->actingAsMember($doctorAtF1, $org)->getJson("/api/v1/patients/{$patientAtF2->id}")->assertOk();
        $this->actingAsMember($doctorAtF1, $org)->getJson("/api/v1/patients/{$patientAtF2->id}/medical-history")->assertNotFound();
        $this->actingAsMember($doctorAtF1, $org)->getJson("/api/v1/patients/{$patientAtF2->id}/documents")->assertNotFound();
    }

    public function test_break_glass_grants_read_only_clinical_access_and_is_audited(): void
    {
        $org = $this->makeOrg();
        $f1 = $this->makeFacility($org, 'F1');
        $f2 = $this->makeFacility($org, 'F2');
        $patient = $this->makePatient($org, $f2);
        $doctor = $this->member($org, 'Doctor', [$f1->id]);
        $this->inTenant($org, fn () => $patient->allergies()->create(['allergen' => 'Latex', 'severity' => 'severe']));

        $this->actingAsMember($doctor, $org)->postJson('/api/v1/break-glass', [
            'justification' => 'Collapsed visitor brought into casualty, need allergy history.', 'scope' => 'patient', 'scope_id' => $patient->id, 'hours' => 1,
        ])->assertCreated();

        $history = $this->actingAsMember($doctor, $org)->getJson("/api/v1/patients/{$patient->id}/medical-history")->assertOk();
        $history->assertJsonPath('data.access_mode', 'break_glass')->assertJsonPath('data.allergies.0.allergen', 'Latex');
        $this->assertTrue(AuditLog::query()->where('action', 'patient.history.viewed_break_glass')->where('entity_id', $patient->id)->exists());

        $this->actingAsMember($doctor, $org)->postJson("/api/v1/patients/{$patient->id}/allergies", ['allergen' => 'Dust'])->assertForbidden();

        $this->travel(2)->hours();
        $this->actingAsMember($doctor, $org)->getJson("/api/v1/patients/{$patient->id}/medical-history")->assertNotFound();
    }

    public function test_break_glass_for_one_patient_does_not_open_another(): void
    {
        $org = $this->makeOrg();
        $f1 = $this->makeFacility($org, 'F1');
        $f2 = $this->makeFacility($org, 'F2');
        $granted = $this->makePatient($org, $f2);
        $other = $this->makePatient($org, $f2);
        $doctor = $this->member($org, 'Doctor', [$f1->id]);

        $this->actingAsMember($doctor, $org)->postJson('/api/v1/break-glass', [
            'justification' => 'Collapsed visitor brought into casualty, need allergy history.', 'scope' => 'patient', 'scope_id' => $granted->id,
        ])->assertCreated();

        $this->actingAsMember($doctor, $org)->getJson("/api/v1/patients/{$other->id}/medical-history")->assertNotFound();
    }

    public function test_clinicians_manage_history_and_alerts_for_their_patients(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $patient = $this->makePatient($org, $f);
        $nurse = $this->member($org, 'Nurse', [$f->id]);

        $this->actingAsMember($nurse, $org)->postJson("/api/v1/patients/{$patient->id}/allergies", ['allergen' => 'Penicillin', 'severity' => 'life_threatening'])->assertCreated();
        $this->actingAsMember($nurse, $org)->postJson("/api/v1/patients/{$patient->id}/conditions", ['name' => 'Hypertension', 'icd10_code' => 'I10'])->assertCreated();
        $this->actingAsMember($nurse, $org)->postJson("/api/v1/patients/{$patient->id}/conditions", ['name' => 'Bad', 'icd10_code' => 'not-a-code'])->assertStatus(422);
        $alert = $this->actingAsMember($nurse, $org)->postJson("/api/v1/patients/{$patient->id}/alerts", ['type' => 'safety', 'severity' => 'critical', 'message' => 'Fall risk'])->json('data.id');

        $history = $this->actingAsMember($nurse, $org)->getJson("/api/v1/patients/{$patient->id}/medical-history")->assertOk();
        $this->assertCount(1, $history->json('data.allergies'));
        $this->assertCount(1, $history->json('data.alerts'));

        $this->actingAsMember($nurse, $org)->postJson("/api/v1/patients/{$patient->id}/alerts/{$alert}/resolve")->assertOk();
        $this->assertCount(0, $this->actingAsMember($nurse, $org)->getJson("/api/v1/patients/{$patient->id}/medical-history")->json('data.alerts'));
    }

    public function test_documents_are_validated_stored_privately_and_downloads_are_audited(): void
    {
        Storage::fake('local');
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $patient = $this->makePatient($org, $f);
        $doctor = $this->member($org, 'Doctor', [$f->id]);

        $this->actingAsMember($doctor, $org)->postJson("/api/v1/patients/{$patient->id}/documents", [
            'file' => $this->realUpload('evil.pdf', '<?php echo "pwned";'),
        ])->assertStatus(422);

        $id = $this->actingAsMember($doctor, $org)->postJson("/api/v1/patients/{$patient->id}/documents", [
            'file' => $this->realUpload('referral.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"), 'category' => 'referral',
        ])->assertCreated()->assertJsonMissingPath('data.storage_path')->json('data.id');

        $stored = DB::table('patient_documents')->where('id', $id)->value('storage_path');
        $this->assertStringStartsWith("patients/{$org->id}/{$patient->id}/", $stored);
        Storage::disk('local')->assertExists($stored);

        $this->actingAsMember($doctor, $org)->get("/api/v1/patients/{$patient->id}/documents/{$id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertTrue(AuditLog::query()->where('action', 'patient.document.downloaded')->where('entity_id', $id)->exists());

        $other = $this->makeOrg('Org B');
        $docB = $this->member($other, 'Doctor');
        $this->actingAsMember($docB, $other)->get("/api/v1/patients/{$patient->id}/documents/{$id}")->assertNotFound();
    }

    /** A real file on disk: Laravel's fake uploads report the mime type from the file name, which would hide a disguised file. */
    private function realUpload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    public function test_consents_can_be_recorded_and_revoked_once(): void
    {
        $org = $this->makeOrg();
        $f = $this->makeFacility($org, 'F1');
        $patient = $this->makePatient($org, $f);
        $reception = $this->member($org, 'Receptionist', [$f->id]);

        $id = $this->actingAsMember($reception, $org)->postJson("/api/v1/patients/{$patient->id}/consents", ['type' => 'data_sharing', 'granted' => true])
            ->assertCreated()->json('data.id');
        $this->actingAsMember($reception, $org)->postJson("/api/v1/patients/{$patient->id}/consents/{$id}/revoke")->assertOk()->assertJsonPath('data.granted', false);
        $this->actingAsMember($reception, $org)->postJson("/api/v1/patients/{$patient->id}/consents/{$id}/revoke")->assertStatus(422);
    }

    public function test_database_rejects_a_child_row_pointing_at_another_tenants_patient(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $patientB = $this->makePatient($b, $this->makeFacility($b, 'FB'));

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('patient_allergies')->insert([
            'id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $a->id, 'patient_id' => $patientB->id,
            'allergen' => 'X', 'severity' => 'mild', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
