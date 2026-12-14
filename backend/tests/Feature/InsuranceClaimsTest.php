<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Pre-authorizations, filing deadlines, resubmission of rejected claims, the claim form for the insurer, and receivables ageing. */
class InsuranceClaimsTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $accountant;

    private $officer;

    private $officerF2;

    private $cashier;

    private $doctor;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Claims Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1', 'General Hospital');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $this->officer = $this->member($this->org, 'Insurance Officer', [$this->f1->id]);
        $this->officerF2 = $this->member($this->org, 'Insurance Officer', [$this->f2->id]);
        $this->cashier = $this->member($this->org, 'Cashier', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function insurer(array $extra = [], string $code = 'HMO1'): string
    {
        return $this->as($this->officer)->postJson('/api/v1/insurers', $extra + ['code' => $code, 'name' => 'Acme Health HMO', 'type' => 'hmo'])->assertCreated()->json('data.id');
    }

    private function policy(string $insurer, int $percent = 100): string
    {
        return $this->as($this->officer)->postJson('/api/v1/patient-policies', ['patient_id' => $this->patient->id, 'insurer_id' => $insurer, 'member_number' => 'ACM-12345678', 'coverage_percent' => $percent])
            ->assertCreated()->json('data.id');
    }

    private function invoice(int $amount = 1000000, ?string $encounterId = null): string
    {
        $id = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id] + ($encounterId ? ['encounter_id' => $encounterId] : []))->assertCreated()->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/items", ['type' => 'manual', 'description' => 'Appendectomy', 'category' => 'procedure', 'unit_price_minor' => $amount])->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();

        return $id;
    }

    private function claim(string $invoice, string $policy, int $amount, array $extra = [])
    {
        return $this->as($this->officer)->postJson('/api/v1/claims', ['invoice_id' => $invoice, 'policy_id' => $policy, 'amount_minor' => $amount] + $extra);
    }

    private function preAuth(string $policy, array $extra = [])
    {
        return $this->as($this->officer)->postJson('/api/v1/pre-authorizations', $extra + ['patient_id' => $this->patient->id, 'policy_id' => $policy, 'facility_id' => $this->f1->id,
            'description' => 'Appendectomy, 2 nights inpatient', 'estimated_minor' => 900000]);
    }

    private function approve(string $preAuthId, array $extra = [])
    {
        return $this->as($this->officer)->postJson("/api/v1/pre-authorizations/{$preAuthId}/decision", $extra + ['outcome' => 'approved', 'authorization_code' => 'AUTH-77',
            'approved_minor' => 800000, 'valid_until' => now()->addDays(10)->toDateString()]);
    }

    // ------------------------------------------------------------ pre-authorization

    public function test_a_pre_authorization_is_requested_then_decided_once(): void
    {
        $policy = $this->policy($this->insurer());
        $pa = $this->preAuth($policy)->assertCreated()->assertJsonPath('data.number', 'PA-000001')->assertJsonPath('data.status', 'requested');
        $id = $pa->json('data.id');
        $this->assertStringNotContainsString('Appendectomy', (string) DB::table('pre_authorizations')->where('id', $id)->value('description'), 'Encrypted at rest.');
        $this->assertSame('Appendectomy, 2 nights inpatient', $pa->json('data.description'));

        $this->approve($id, ['authorization_code' => null])->assertStatus(422)->assertJsonPath('error.code', 'approval_details_required');
        $this->approve($id, ['valid_until' => now()->subDay()->toDateString()])->assertStatus(422)->assertJsonPath('error.code', 'valid_until_in_past');
        $this->as($this->officer)->postJson("/api/v1/pre-authorizations/{$id}/decision", ['outcome' => 'declined'])->assertStatus(422)->assertJsonPath('error.code', 'reason_required');

        $done = $this->approve($id)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.remaining_minor', 800000);
        $this->assertSame('AUTH-77', $done->json('data.authorization_code'));
        $this->approve($id)->assertStatus(409)->assertJsonPath('error.code', 'preauth_not_pending');
        $this->as($this->officer)->postJson("/api/v1/pre-authorizations/{$id}/cancel")->assertStatus(409);
        $this->assertTrue(AuditLog::query()->where('action', 'preauth.approved')->where('entity_id', $id)->exists());
    }

    public function test_declining_and_cancelling_a_pre_authorization(): void
    {
        $policy = $this->policy($this->insurer());
        $a = $this->preAuth($policy)->json('data.id');
        $this->as($this->officer)->postJson("/api/v1/pre-authorizations/{$a}/decision", ['outcome' => 'declined', 'note' => 'Not a covered procedure'])->assertOk()->assertJsonPath('data.status', 'declined');
        $b = $this->preAuth($policy)->json('data.id');
        $this->as($this->officer)->postJson("/api/v1/pre-authorizations/{$b}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->officer)->postJson("/api/v1/pre-authorizations/{$b}/decision", ['outcome' => 'declined', 'note' => 'Too late now'])->assertStatus(409);

        $this->assertCount(1, $this->as($this->officer)->getJson('/api/v1/pre-authorizations?status=declined')->json('data'));
        $this->assertCount(2, $this->as($this->officer)->getJson('/api/v1/pre-authorizations')->json('data'));
    }

    public function test_a_request_needs_a_valid_policy_for_that_patient_and_access_is_limited(): void
    {
        $insurer = $this->insurer();
        $policy = $this->policy($insurer);
        $other = $this->makePatient($this->org, $this->f1);
        $this->preAuth($policy, ['patient_id' => $other->id])->assertStatus(422)->assertJsonPath('error.code', 'policy_patient_mismatch');
        $this->as($this->officer)->patchJson("/api/v1/patient-policies/{$policy}", ['is_active' => false])->assertOk();
        $this->preAuth($policy)->assertStatus(422)->assertJsonPath('error.code', 'policy_not_valid');
        $this->as($this->officer)->patchJson("/api/v1/patient-policies/{$policy}", ['is_active' => true])->assertOk();

        $id = $this->preAuth($policy)->assertCreated()->json('data.id');
        $this->as($this->cashier)->getJson('/api/v1/pre-authorizations')->assertForbidden();
        $this->as($this->officerF2)->getJson("/api/v1/pre-authorizations/{$id}")->assertNotFound();
        $this->assertSame([], $this->as($this->officerF2)->getJson('/api/v1/pre-authorizations')->json('data'));
        $this->preAuth($policy, ['facility_id' => $this->f2->id])->assertNotFound();
    }

    public function test_a_claim_can_be_drawn_on_an_approval_up_to_what_is_left(): void
    {
        $policy = $this->policy($this->insurer());
        $pa = $this->preAuth($policy)->json('data.id');
        $invoice = $this->invoice();
        $this->claim($invoice, $policy, 100000, ['pre_authorization_id' => $pa])->assertStatus(422)->assertJsonPath('error.code', 'preauth_not_usable');   // still only requested
        $this->approve($pa)->assertOk();

        $first = $this->claim($invoice, $policy, 500000, ['pre_authorization_id' => $pa])->assertCreated();
        $this->assertSame($pa, $first->json('data.pre_authorization_id'));
        $this->assertSame(300000, $this->as($this->officer)->getJson("/api/v1/pre-authorizations/{$pa}")->json('data.remaining_minor'));
        $this->claim($invoice, $policy, 400000, ['pre_authorization_id' => $pa])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_preauth')->assertJsonPath('error.details.remaining_minor', 300000);

        // a cancelled claim gives its share back
        $this->as($this->officer)->postJson('/api/v1/claims/'.$first->json('data.id').'/cancel')->assertOk();
        $this->assertSame(800000, $this->as($this->officer)->getJson("/api/v1/pre-authorizations/{$pa}")->json('data.remaining_minor'));
    }

    public function test_an_expired_or_foreign_approval_cannot_carry_a_claim(): void
    {
        $insurer = $this->insurer();
        $policy = $this->policy($insurer);
        $pa = $this->preAuth($policy)->json('data.id');
        $this->approve($pa)->assertOk();
        $invoice = $this->invoice();

        DB::table('pre_authorizations')->where('id', $pa)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->assertSame('expired', $this->as($this->officer)->getJson("/api/v1/pre-authorizations/{$pa}")->json('data.effective_status'));
        $this->claim($invoice, $policy, 100000, ['pre_authorization_id' => $pa])->assertStatus(422)->assertJsonPath('error.code', 'preauth_not_usable');

        // an approval for another policy of the same patient
        $second = $this->as($this->officer)->postJson('/api/v1/patient-policies', ['patient_id' => $this->patient->id, 'insurer_id' => $this->insurer([], 'HMO2'), 'member_number' => 'ZZZ-99999999', 'coverage_percent' => 100])->json('data.id');
        DB::table('pre_authorizations')->where('id', $pa)->update(['valid_until' => now()->addDays(5)->toDateString()]);
        $this->claim($invoice, $second, 100000, ['pre_authorization_id' => $pa])->assertStatus(422)->assertJsonPath('error.code', 'preauth_policy_mismatch');
        $this->claim($invoice, $policy, 100000, ['pre_authorization_id' => 'x'])->assertStatus(422);
    }

    public function test_an_insurer_that_demands_pre_authorization_gets_no_claim_without_one(): void
    {
        $insurer = $this->insurer(['requires_preauth' => true]);
        $policy = $this->policy($insurer);
        $invoice = $this->invoice();
        $this->claim($invoice, $policy, 100000)->assertStatus(422)->assertJsonPath('error.code', 'preauth_required');

        $pa = $this->preAuth($policy)->json('data.id');
        $this->approve($pa)->assertOk();
        $this->claim($invoice, $policy, 100000, ['pre_authorization_id' => $pa])->assertCreated();

        // and an insurer that does not demand one is unaffected
        $this->as($this->officer)->patchJson("/api/v1/insurers/{$insurer}", ['requires_preauth' => false])->assertOk();
        $this->claim($invoice, $policy, 100000)->assertCreated();
    }

    // ------------------------------------------------------------ filing deadline

    public function test_a_claim_filed_after_the_insurers_deadline_is_refused(): void
    {
        $insurer = $this->insurer(['filing_days' => 30]);
        $policy = $this->policy($insurer);
        $invoice = $this->invoice();
        $draft = $this->claim($invoice, $policy, 100000)->assertCreated()->json('data.id');

        DB::table('invoices')->where('id', $invoice)->update(['issued_at' => now()->subDays(31)]);
        $late = $this->claim($invoice, $policy, 100000)->assertStatus(422)->assertJsonPath('error.code', 'filing_deadline_passed');
        $this->assertSame(now()->subDays(31)->addDays(30)->toDateString(), $late->json('error.details.deadline'));
        $this->as($this->officer)->postJson("/api/v1/claims/{$draft}/submit")->assertStatus(422)->assertJsonPath('error.code', 'filing_deadline_passed');

        DB::table('invoices')->where('id', $invoice)->update(['issued_at' => now()->subDays(29)]);
        $this->as($this->officer)->postJson("/api/v1/claims/{$draft}/submit")->assertOk();
        $this->as($this->officer)->postJson('/api/v1/insurers', ['code' => 'BAD', 'name' => 'x', 'type' => 'hmo', 'filing_days' => 0])->assertStatus(422);
    }

    // ------------------------------------------------------------ resubmission

    /** A submitted claim the insurer rejected outright. */
    private function rejected(string $invoice, string $policy, int $amount = 500000, array $extra = []): string
    {
        $id = $this->claim($invoice, $policy, $amount, $extra)->assertCreated()->json('data.id');
        $this->as($this->officer)->postJson("/api/v1/claims/{$id}/submit")->assertOk();
        $this->as($this->officer)->postJson("/api/v1/claims/{$id}/adjudicate", ['approved_minor' => 0, 'rejection_reason' => 'Wrong member number on the form'])->assertOk()->assertJsonPath('data.status', 'rejected');

        return $id;
    }

    public function test_a_rejected_claim_can_be_resubmitted_once_with_a_note(): void
    {
        $policy = $this->policy($this->insurer());
        $invoice = $this->invoice();
        $old = $this->rejected($invoice, $policy);
        $note = 'Corrected the member number and attached the referral.';

        $this->as($this->officer)->postJson("/api/v1/claims/{$old}/resubmit", ['note' => 'short'])->assertStatus(422);
        $new = $this->as($this->officer)->postJson("/api/v1/claims/{$old}/resubmit", ['note' => $note])->assertCreated();
        $this->assertSame('draft', $new->json('data.status'));
        $this->assertSame($old, $new->json('data.resubmission_of'));
        $this->assertSame(1, $new->json('data.resubmission_count'));
        $this->assertSame(500000, $new->json('data.claimed_minor'), 'Defaults to the amount that was rejected.');
        $this->assertSame($new->json('data.id'), DB::table('claims')->where('id', $old)->value('resubmitted_as'));
        $this->assertTrue(AuditLog::query()->where('action', 'claim.resubmitted')->where('entity_id', $old)->exists());

        $this->as($this->officer)->postJson("/api/v1/claims/{$old}/resubmit", ['note' => $note])->assertStatus(409)->assertJsonPath('error.code', 'already_resubmitted');
        $this->assertSame(2, DB::table('claims')->count());

        // the new claim follows the normal lifecycle
        $this->as($this->officer)->postJson('/api/v1/claims/'.$new->json('data.id').'/submit')->assertOk();
    }

    public function test_only_rejected_claims_can_be_resubmitted_and_the_chain_is_limited(): void
    {
        config(['salora.insurance.max_resubmissions' => 1]);
        $policy = $this->policy($this->insurer());
        $invoice = $this->invoice();
        $note = 'Corrected the member number and attached the referral.';

        $draft = $this->claim($invoice, $policy, 100000)->json('data.id');
        $this->as($this->officer)->postJson("/api/v1/claims/{$draft}/resubmit", ['note' => $note])->assertStatus(409)->assertJsonPath('error.code', 'claim_not_rejected');
        $this->as($this->officer)->postJson("/api/v1/claims/{$draft}/cancel")->assertOk();

        $first = $this->rejected($invoice, $policy);
        $second = $this->as($this->officer)->postJson("/api/v1/claims/{$first}/resubmit", ['note' => $note, 'amount_minor' => 400000])->assertCreated();
        $this->assertSame(400000, $second->json('data.claimed_minor'));
        $secondId = $second->json('data.id');
        $this->as($this->officer)->postJson("/api/v1/claims/{$secondId}/submit")->assertOk();
        $this->as($this->officer)->postJson("/api/v1/claims/{$secondId}/adjudicate", ['approved_minor' => 0, 'rejection_reason' => 'Still not covered'])->assertOk();
        $this->as($this->officer)->postJson("/api/v1/claims/{$secondId}/resubmit", ['note' => $note])->assertStatus(409)->assertJsonPath('error.code', 'resubmission_limit');
    }

    public function test_a_resubmission_still_obeys_cover_and_the_database_allows_one_per_claim(): void
    {
        $policy = $this->policy($this->insurer(), 50);
        $invoice = $this->invoice();
        $old = $this->rejected($invoice, $policy, 500000);
        $this->as($this->officer)->postJson("/api/v1/claims/{$old}/resubmit", ['note' => 'Corrected the form.', 'amount_minor' => 600000])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_cover');
        $this->assertSame(1, DB::table('claims')->count());

        $new = $this->as($this->officer)->postJson("/api/v1/claims/{$old}/resubmit", ['note' => 'Corrected the form.'])->assertCreated()->json('data.id');
        $this->expectException(QueryException::class);   // a second claim pointing at the same rejected one is refused by the unique index
        DB::table('claims')->where('id', $new)->get()->each(function ($row) use ($old) {
            $copy = (array) $row;
            $copy['id'] = (string) \Illuminate\Support\Str::ulid();
            $copy['number'] = 'CLM-999999';
            $copy['resubmission_of'] = $old;
            DB::table('claims')->insert($copy);
        });
    }

    public function test_resubmission_carries_the_pre_authorization_and_checks_it_again(): void
    {
        $insurer = $this->insurer(['requires_preauth' => true]);
        $policy = $this->policy($insurer);
        $pa = $this->preAuth($policy)->json('data.id');
        $this->approve($pa)->assertOk();
        $invoice = $this->invoice();
        $old = $this->rejected($invoice, $policy, 500000, ['pre_authorization_id' => $pa]);
        $this->assertSame(800000, $this->as($this->officer)->getJson("/api/v1/pre-authorizations/{$pa}")->json('data.remaining_minor'), 'A rejected claim gives its share back.');

        $new = $this->as($this->officer)->postJson("/api/v1/claims/{$old}/resubmit", ['note' => 'Corrected the form.'])->assertCreated();
        $this->assertSame($pa, $new->json('data.pre_authorization_id'));
    }

    // ------------------------------------------------------------ claim form

    public function test_the_claim_form_gives_the_insurer_what_it_needs_and_is_audited(): void
    {
        $encounter = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $cat = $this->as($this->doctor)->getJson('/api/v1/diagnoses?q=hypertension')->json('data.0.id');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$encounter}/diagnoses", ['catalogue_id' => $cat, 'is_primary' => true])->assertCreated();
        $ruledOut = $this->as($this->doctor)->postJson("/api/v1/encounters/{$encounter}/diagnoses", ['description' => 'Gout'])->json('data.id');
        $this->as($this->doctor)->patchJson("/api/v1/encounter-diagnoses/{$ruledOut}", ['status' => 'ruled_out'])->assertOk();

        $insurer = $this->insurer();
        $policy = $this->policy($insurer, 80);
        $invoice = $this->invoice(1000000, $encounter);
        $pa = $this->preAuth($policy)->json('data.id');
        $this->approve($pa)->assertOk();
        $claim = $this->claim($invoice, $policy, 700000, ['pre_authorization_id' => $pa])->json('data.id');

        $form = $this->as($this->officer)->getJson("/api/v1/claims/{$claim}/form")->assertOk()->json('data');
        $this->assertSame('insurance_claim', $form['type']);
        $this->assertSame('CLM-000001', $form['number']);
        $this->assertSame('ACM-12345678', $form['member']['member_number'], 'The insurer needs the whole number.');
        $this->assertSame($this->patient->mrn, $form['member']['mrn']);
        $this->assertSame('Acme Health HMO', $form['insurer']['name']);
        $this->assertSame('General Hospital', $form['provider']['facility']);
        $this->assertSame(700000, $form['claimed_minor']);
        $this->assertSame('Appendectomy', $form['invoice']['lines'][0]['description']);
        $this->assertSame(1000000, $form['invoice']['lines'][0]['line_total_minor']);
        $this->assertSame('AUTH-77', $form['authorization']['code']);
        $this->assertSame('PA-000001', $form['authorization']['pre_authorization']);
        $this->assertNull($form['diagnoses'], 'The insurance officer may not read diagnoses.');
        $this->assertTrue($form['diagnoses_withheld']);
        $this->assertTrue(AuditLog::query()->where('action', 'claim.form_viewed')->where('entity_id', $claim)->exists());

        $this->as($this->officer)->getJson('/api/v1/claims?number=CLM-000001')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->cashier)->getJson("/api/v1/claims/{$claim}/form")->assertForbidden();
        $this->as($this->officerF2)->getJson("/api/v1/claims/{$claim}/form")->assertNotFound();

        // a reader who may see diagnoses gets the active coded ones only
        $owner = $this->member($this->org, 'Organization Owner');   // holds every permission, including insurance.manage and diagnoses.view
        $withDx = $this->as($owner)->getJson("/api/v1/claims/{$claim}/form")->assertOk()->json('data');
        $this->assertSame(['I10'], array_column($withDx['diagnoses'], 'code'));
        $this->assertFalse($withDx['diagnoses_withheld']);
    }

    // ------------------------------------------------------------ ageing

    public function test_the_ageing_report_buckets_what_insurers_owe(): void
    {
        $hmo1 = $this->insurer([], 'HMO1');
        $hmo2 = $this->insurer([], 'HMO2');
        $p1 = $this->policy($hmo1);
        $p2 = $this->as($this->officer)->postJson('/api/v1/patient-policies', ['patient_id' => $this->patient->id, 'insurer_id' => $hmo2, 'member_number' => 'ZZZ-99999999', 'coverage_percent' => 100])->json('data.id');

        $submit = function (string $policy, int $amount, int $daysAgo) {
            $id = $this->claim($this->invoice(2000000), $policy, $amount)->assertCreated()->json('data.id');
            $this->as($this->officer)->postJson("/api/v1/claims/{$id}/submit")->assertOk();
            DB::table('claims')->where('id', $id)->update(['submitted_at' => now()->subDays($daysAgo)]);

            return $id;
        };
        $submit($p1, 100000, 5);
        $submit($p1, 200000, 45);
        $old = $submit($p1, 300000, 120);
        $paid = $submit($p2, 400000, 70);
        $this->as($this->officer)->postJson("/api/v1/claims/{$old}/adjudicate", ['approved_minor' => 250000, 'rejection_reason' => 'Part not covered'])->assertOk();
        $this->as($this->officer)->postJson("/api/v1/claims/{$old}/settlements", ['amount_minor' => 100000, 'reference' => 'REM-1'])->assertOk();   // 150,000 still owed
        $this->as($this->officer)->postJson("/api/v1/claims/{$paid}/adjudicate", ['approved_minor' => 400000])->assertOk();
        $this->as($this->officer)->postJson("/api/v1/claims/{$paid}/settlements", ['amount_minor' => 400000, 'reference' => 'REM-2'])->assertOk();   // fully paid: owes nothing
        $this->claim($this->invoice(2000000), $p1, 50000)->assertCreated();   // a draft owes nothing yet

        $r = $this->as($this->officer)->getJson('/api/v1/claims/aging')->assertOk()->json('data');
        $this->assertSame(450000, $r['owed_minor']);
        $this->assertSame(['0_30' => 100000, '31_60' => 200000, '61_90' => 0, 'over_90' => 150000], $r['buckets_minor']);
        $this->assertCount(1, $r['insurers']);
        $this->assertSame('Acme Health HMO', $r['insurers'][0]['insurer']);
        $this->assertSame(3, $r['insurers'][0]['claims']);

        // looking at it from a later date moves claims into older buckets
        $later = $this->as($this->officer)->getJson('/api/v1/claims/aging?as_of='.now()->addDays(30)->toDateString())->json('data');
        $this->assertSame(['0_30' => 0, '31_60' => 100000, '61_90' => 200000, 'over_90' => 150000], $later['buckets_minor']);

        $this->as($this->accountant)->getJson('/api/v1/claims/aging')->assertOk();
        $this->as($this->doctor)->getJson('/api/v1/claims/aging')->assertForbidden();
        $this->assertSame(0, $this->as($this->officerF2)->getJson('/api/v1/claims/aging')->json('data.owed_minor'), 'Another facility sees none of it.');
    }
}
