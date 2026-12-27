<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPatientPortal;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class PatientRecordsTest extends TestCase
{
    use MakesPatientPortal, MakesTenants, RefreshDatabase;

    private string $token;

    private $person;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.lab.qc_required' => false]);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->setUpHospital();
        $this->token = $this->signUp();
        $this->person = $this->makePatient($this->org, $this->f1, ['first_name' => 'Chidi', 'last_name' => 'Okeke', 'date_of_birth' => '1990-05-17', 'sex' => 'male', 'phone' => '08031234567']);
    }

    private function mine(string $what)
    {
        return $this->patient($this->token)->getJson("/api/v1/patient/{$what}")->assertOk();
    }

    private function encounter($patient = null): string
    {
        return $this->staff($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => ($patient ?? $this->person)->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
    }

    private function prescribe($patient = null, string $medicine = 'Amoxicillin'): void
    {
        $this->staff($this->doctor)->postJson('/api/v1/encounters/'.$this->encounter($patient).'/prescriptions', ['items' => [['medication_name' => $medicine, 'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'three times a day', 'duration_days' => 5]]])->assertCreated();
    }

    public function test_a_patient_sees_that_a_medicine_was_stopped_but_not_the_doctors_reason(): void
    {
        $this->prescribe();
        $this->connect($this->token, $this->person->id)->assertCreated();
        $this->mine('prescriptions')->assertJsonPath('data.0.items.0.stopped_at', null);
        $this->staff($this->doctor)->postJson('/api/v1/prescription-items/'.DB::table('prescription_items')->value('id').'/stop', ['reason' => 'Suspected misuse'])->assertOk();
        $shown = $this->mine('prescriptions')->assertOk();
        $this->assertNotNull($shown->json('data.0.items.0.stopped_at'));
        $this->assertStringNotContainsString('misuse', $shown->getContent());
    }

    /** A verified haemoglobin result. @return array{0: string, 1: string} item id, scientist-entered result id */
    private function labResult(bool $withRange = true): array
    {
        $a = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $b = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $test = $this->staff($a)->postJson('/api/v1/lab-tests', ['code' => 'HB', 'name' => 'Haemoglobin', 'specimen_type' => 'blood'])->assertCreated()->json('data.id');
        $param = $this->staff($a)->postJson("/api/v1/lab-tests/{$test}/parameters", ['code' => 'HB', 'name' => 'Haemoglobin', 'unit' => 'g/dL'])->json('data.id');
        $withRange && $this->staff($a)->postJson("/api/v1/lab-parameters/{$param}/ranges", ['sex' => 'male', 'low' => 13, 'high' => 17])->assertCreated();
        $req = $this->staff($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->person->id, 'encounter_id' => $this->encounter(), 'test_ids' => [$test]])->assertCreated()->json('data');
        $item = $req['items'][0]['id'];
        foreach ($this->staff($a)->postJson("/api/v1/lab-requests/{$req['id']}/samples")->assertCreated()->json('data') as $s) {
            $this->staff($a)->postJson("/api/v1/lab-samples/{$s['id']}/receive")->assertOk();
        }
        $this->staff($a)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => [['parameter_id' => $param, 'value' => '11.2']]])->assertSuccessful();
        $this->staff($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/release")->assertStatus(409)->assertJsonPath('error.code', 'not_verified');
        $this->staff($b)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertOk();

        return [$item, DB::table('lab_results')->where('request_item_id', $item)->value('id')];
    }

    // ------------------------------------------------------------ connecting

    public function test_signing_up_with_someones_details_shows_nothing_until_the_desk_connects_it(): void
    {
        $this->prescribe();
        $this->mine('prescriptions')->assertJsonPath('data', [])->assertJsonPath('meta.hospitals', []);
        $this->connect($this->token, $this->person->id, ['identity_checked' => false])->assertStatus(422);
        $this->connect($this->token, $this->person->id)->assertCreated();
        $this->mine('prescriptions')->assertJsonPath('data.0.items.0.medicine', 'Amoxicillin')->assertJsonPath('meta.hospitals.0.name', 'Portal Org');
        $this->assertNotNull(AuditLog::query()->where('action', 'patient.app_connected')->where('actor_user_id', $this->reception->id)->first());
        $this->assertSame('patient', AuditLog::query()->where('action', 'patient_portal.prescriptions_viewed')->firstOrFail()->actor_type);

        $this->staff($this->reception)->getJson("/api/v1/patients/{$this->person->id}/app-access")->assertJsonPath('data.connected', true);
        $this->staff($this->reception)->deleteJson("/api/v1/patients/{$this->person->id}/app-access")->assertOk();
        $this->mine('prescriptions')->assertJsonPath('data', []);
    }

    public function test_codes_are_single_use_short_lived_and_replaced(): void
    {
        $url = "/api/v1/patients/{$this->person->id}/app-access";
        $first = $this->patient($this->token)->postJson('/api/v1/patient/connect-code')->json('data.code');
        $second = $this->patient($this->token)->postJson('/api/v1/patient/connect-code')->json('data.code');
        $this->staff($this->reception)->postJson($url, ['code' => $first, 'identity_checked' => true])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->staff($this->doctor)->postJson($url, ['code' => $second, 'identity_checked' => true])->assertForbidden();
        $this->staff($this->reception)->postJson($url, ['code' => ' '.mb_strtolower($second), 'identity_checked' => true])->assertCreated();
        $this->staff($this->reception)->postJson($url, ['code' => $second, 'identity_checked' => true])->assertStatus(422);
        $third = $this->patient($this->token)->postJson('/api/v1/patient/connect-code')->json('data.code');
        $this->travel(11)->minutes();
        $this->staff($this->reception)->postJson($url, ['code' => $third, 'identity_checked' => true])->assertStatus(422);
        $this->assertStringNotContainsString(str_replace('-', '', $third), json_encode(DB::table('patient_connect_codes')->get()));
    }

    public function test_different_details_need_a_second_look_and_one_account_has_one_record_per_hospital(): void
    {
        $someone = $this->makePatient($this->org, $this->f1, ['first_name' => 'Musa', 'last_name' => 'Bello', 'date_of_birth' => '1970-01-01']);
        $this->connect($this->token, $someone->id)->assertStatus(409)->assertJsonPath('error.code', 'details_differ')->assertJsonPath('error.details.differs', ['date_of_birth', 'last_name']);
        $this->connect($this->token, $this->person->id)->assertCreated();
        $this->connect($this->token, $someone->id, ['details_confirmed' => true])->assertStatus(409)->assertJsonPath('error.code', 'linked_to_other');

        $b = $this->makeOrg('Other Org', 'professional');
        $clerk = $this->member($b, 'Receptionist');
        $code = $this->patient($this->token)->postJson('/api/v1/patient/connect-code')->json('data.code');
        $this->staff($clerk, $b)->postJson("/api/v1/patients/{$this->person->id}/app-access", ['code' => $code, 'identity_checked' => true])->assertNotFound();
    }

    // ------------------------------------------------------------ what is shown

    public function test_each_person_sees_only_their_own_records_and_no_internal_details(): void
    {
        $someone = $this->makePatient($this->org, $this->f1, ['first_name' => 'Musa', 'last_name' => 'Bello']);
        $this->prescribe($someone, 'Metformin');
        $this->prescribe();
        $this->connect($this->token, $this->person->id)->assertCreated();
        $rows = $this->mine('prescriptions')->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(['number', 'status', 'hospital', 'prescribed_by', 'date', 'valid_until', 'items'], array_keys($rows[0]));
        $this->assertStringNotContainsString('Metformin', json_encode($rows));
        $this->assertStringNotContainsString($this->org->id, json_encode($rows));
        $this->assertStringContainsString('no-store', $this->mine('prescriptions')->headers->get('Cache-Control'));
    }

    public function test_only_issued_bills_are_shown_with_what_is_left_to_pay(): void
    {
        $this->connect($this->token, $this->person->id)->assertCreated();
        $clerk = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $id = $this->staff($clerk)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->person->id])->assertCreated()->json('data.id');
        $this->staff($clerk)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Dressing', 'category' => 'procedure', 'quantity' => '2', 'unit_price_minor' => 150000])->assertSuccessful();
        $this->mine('bills')->assertJsonPath('data', []);
        $this->staff($clerk)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
        $this->mine('bills')->assertJsonPath('data.0.total_minor', 300000)->assertJsonPath('data.0.balance_minor', 300000)->assertJsonPath('data.0.items.0.description', 'Dressing')->assertJsonMissingPath('data.0.id');
    }

    public function test_a_lab_result_appears_only_after_a_clinician_releases_it_and_a_correction_hides_it_again(): void
    {
        $this->connect($this->token, $this->person->id)->assertCreated();
        [$item, $result] = $this->labResult();
        $this->mine('lab-results')->assertJsonPath('data', []);
        $scientist = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        foreach ([$scientist, $this->reception, $this->manager, $this->member($this->org, 'Nurse', [$this->f1->id])] as $user) {
            $this->staff($user)->postJson("/api/v1/lab-request-items/{$item}/release")->assertForbidden();
        }
        $this->staff($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/release", ['message' => 'Slightly low. Please come and see me.'])->assertOk();
        $this->staff($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/release")->assertOk();
        $this->assertSame(1, DB::table('lab_result_releases')->count());
        $this->assertStringNotContainsString('Slightly low', json_encode(DB::table('lab_result_releases')->get()));
        $row = $this->mine('lab-results')->json('data.0');
        $this->assertSame(['Haemoglobin', 'Slightly low. Please come and see me.', '11.2', true], [$row['test'], $row['message'], $row['results'][0]['value'], $row['results'][0]['outside_range']]);
        $request = DB::table('lab_request_items')->where('id', $item)->value('request_id');
        $this->assertNotNull($this->staff($this->doctor)->getJson("/api/v1/lab-requests/{$request}")->json('data.items.0.released_to_patient_at'));

        // Corrected: hidden at once, still hidden after it is verified, shown after a new release.
        $this->staff($scientist)->postJson("/api/v1/lab-results/{$result}/correct", ['value' => '14.1', 'reason' => 'Wrong tube read'])->assertCreated();
        $this->mine('lab-results')->assertJsonPath('data', []);
        $this->travel(1)->minutes();
        $this->staff($this->member($this->org, 'Laboratory Scientist', [$this->f1->id]))->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved', 'delta_reviewed' => true])->assertOk();
        $this->mine('lab-results')->assertJsonPath('data', []);
        $this->staff($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/release")->assertOk();
        $this->mine('lab-results')->assertJsonPath('data.0.results.0.value', '14.1')->assertJsonPath('data.0.results.0.outside_range', false);

        $this->staff($this->doctor)->deleteJson("/api/v1/lab-request-items/{$item}/release", ['reason' => 'Released by mistake'])->assertOk();
        $this->mine('lab-results')->assertJsonPath('data', []);
    }

    public function test_a_result_without_a_usual_range_is_not_called_abnormal(): void
    {
        $this->connect($this->token, $this->person->id)->assertCreated();
        [$item] = $this->labResult(false);
        $this->staff($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/release")->assertOk();
        $row = $this->mine('lab-results')->json('data.0.results.0');
        $this->assertSame(['11.2', null], [$row['value'], $row['outside_range']]);
    }

    public function test_a_merged_record_still_reaches_its_owner_and_a_suspended_hospital_shows_nothing(): void
    {
        $twin = $this->makePatient($this->org, $this->f1, ['first_name' => 'Chidi', 'last_name' => 'Okeke-Obi', 'date_of_birth' => '1990-05-17', 'sex' => 'male']);
        $this->prescribe();
        $this->prescribe($twin, 'Paracetamol');
        $this->connect($this->token, $this->person->id)->assertCreated();
        $this->assertCount(1, $this->mine('prescriptions')->json('data'));
        $this->inTenant($this->org, fn () => app(\App\Modules\Patients\Services\PatientMergeService::class)->merge($this->person->refresh(), $twin->refresh(), $this->reception, 'Same person'));
        $this->assertCount(2, $this->mine('prescriptions')->json('data'));
        $this->staff($this->reception)->getJson("/api/v1/patients/{$twin->id}/app-access")->assertJsonPath('data.connected', true);

        DB::table('organizations')->where('id', $this->org->id)->update(['status' => 'suspended']);
        $this->mine('prescriptions')->assertJsonPath('data', [])->assertJsonPath('meta.hospitals', []);
    }
}
