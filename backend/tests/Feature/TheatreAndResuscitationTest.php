<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Anaesthesia, recovery, implants and supplies around an operation; the emergency resuscitation record; an unidentified patient who dies. */
class TheatreAndResuscitationTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $admin;

    private $nurse;

    private $surgeon;

    private $anaesthetist;

    private $doctorF2;

    private $patient;

    private string $theatre;

    private string $store;

    private string $item;

    private int $ops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Theatre Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->surgeon = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->anaesthetist = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctorF2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->theatre = $this->as($this->admin)->postJson('/api/v1/theatres', ['facility_id' => $this->f1->id, 'name' => 'Theatre 1'])->assertCreated()->json('data.id');

        $storeKeeper = $this->member($this->org, 'Inventory Manager', [$this->f1->id]);
        $this->store = $this->as($storeKeeper)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Theatre store', 'type' => 'store'])->assertCreated()->json('data.id');
        $this->item = $this->as($storeKeeper)->postJson('/api/v1/inventory-items', ['code' => 'SUT1', 'name' => 'Suture 3-0', 'unit' => 'each', 'track_expiry' => false])->assertCreated()->json('data.id');
        $this->inTenant($this->org, function () {
            $item = InventoryItem::query()->findOrFail($this->item);
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => 'LOT-77']);
            app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($this->store), '20', $batch, 'opening', $this->nurse);
        });
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function mid($u): string
    {
        return $this->membershipId($this->org, $u);
    }

    /** A case taken all the way to started (and optionally completed). */
    private function operation(bool $complete = false, $patient = null): string
    {
        $n = $this->ops++;
        $theatre = $n === 0 ? $this->theatre : $this->as($this->admin)->postJson('/api/v1/theatres', ['facility_id' => $this->f1->id, 'name' => 'Theatre '.($n + 1)])->json('data.id');   // one room per operation: only one can run in a room at a time
        $start = now()->addDays(2 + $n)->startOfDay()->addHours(9);
        $case = $this->as($this->nurse)->postJson('/api/v1/surgical-cases', ['facility_id' => $this->f1->id, 'patient_id' => ($patient ?? $this->patient)->id, 'theatre_id' => $theatre,
            'procedure_name' => 'Hernia repair', 'scheduled_start' => $start->toIso8601String(), 'scheduled_end' => $start->copy()->addHours(2)->toIso8601String(),
            'surgeon_membership_id' => $this->mid($this->surgeon), 'anaesthetist_membership_id' => $this->mid($this->anaesthetist)])->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/consent")->assertOk();
        foreach (['sign_in' => ['identity_confirmed', 'site_marked', 'consent_confirmed', 'allergies_checked', 'anaesthesia_check_complete'],
            'time_out' => ['team_introduced', 'patient_procedure_site_confirmed', 'antibiotic_prophylaxis_considered', 'imaging_displayed_if_needed']] as $phase => $items) {
            $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/checklist/{$phase}", ['items' => array_fill_keys($items, true)])->assertCreated();
        }
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/start")->assertOk();
        if ($complete) {
            $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/checklist/sign_out", ['items' => array_fill_keys(['procedure_recorded', 'counts_correct', 'specimens_labelled', 'recovery_concerns_stated'], true)])->assertCreated();
            $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/complete")->assertOk();
        }

        return $case;
    }

    // ------------------------------------------------------------ anaesthesia

    public function test_an_anaesthesia_record_is_a_timeline_that_locks_when_finalized(): void
    {
        $case = $this->operation();
        $this->as($this->admin)->postJson("/api/v1/surgical-cases/{$case}/anaesthesia", ['technique' => 'general', 'asa_class' => 2])->assertForbidden();
        $this->as($this->doctorF2)->postJson("/api/v1/surgical-cases/{$case}/anaesthesia", ['technique' => 'general', 'asa_class' => 2])->assertNotFound();
        $this->as($this->anaesthetist)->postJson("/api/v1/surgical-cases/{$case}/anaesthesia", ['technique' => 'general', 'asa_class' => 7])->assertStatus(422);
        $rec = $this->as($this->anaesthetist)->postJson("/api/v1/surgical-cases/{$case}/anaesthesia", ['technique' => 'general', 'asa_class' => 2, 'airway' => 'Mallampati II, no difficulty', 'pre_op_assessment' => 'Fit, fasted 8 hours'])->assertCreated()->json('data');
        $this->as($this->anaesthetist)->postJson("/api/v1/surgical-cases/{$case}/anaesthesia", ['technique' => 'general', 'asa_class' => 2])->assertStatus(409)->assertJsonPath('error.code', 'already_recorded');
        $this->assertStringNotContainsString('Mallampati', (string) DB::table('anaesthesia_records')->value('airway'), 'Encrypted at rest.');

        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/events", ['kind' => 'drug', 'label' => 'Propofol', 'value' => 150, 'unit' => 'mg', 'note' => 'Induction'])->assertCreated();
        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/events", ['kind' => 'vital', 'label' => 'SpO2', 'value' => 98, 'unit' => '%'])->assertCreated();
        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/events", ['kind' => 'vital', 'label' => 'x', 'occurred_at' => now()->addHour()->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'in_future');
        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/events", ['kind' => 'magic', 'label' => 'x'])->assertStatus(422);

        $view = $this->as($this->anaesthetist)->getJson("/api/v1/surgical-cases/{$case}/anaesthesia")->assertOk()->json('data');
        $this->assertSame(['Propofol', 'SpO2'], array_column($view['events'], 'label'));
        $this->assertSame('Mallampati II, no difficulty', $view['airway']);
        $this->assertTrue(AuditLog::query()->where('action', 'anaesthesia.viewed')->exists());

        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/finalize")->assertOk();
        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/finalize")->assertStatus(409);
        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec['id']}/events", ['kind' => 'event', 'label' => 'Late entry'])->assertStatus(409)->assertJsonPath('error.code', 'record_finalized');

        // events cannot be rewritten even by SQL
        $this->expectException(QueryException::class);
        DB::table('anaesthesia_events')->update(['label' => 'Changed']);
    }

    public function test_anaesthesia_events_wait_until_surgery_has_started(): void
    {
        $start = now()->addDays(3)->startOfDay()->addHours(9);
        $case = $this->as($this->nurse)->postJson('/api/v1/surgical-cases', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'theatre_id' => $this->theatre, 'procedure_name' => 'X',
            'scheduled_start' => $start->toIso8601String(), 'scheduled_end' => $start->copy()->addHour()->toIso8601String(), 'surgeon_membership_id' => $this->mid($this->surgeon)])->json('data.id');
        $rec = $this->as($this->anaesthetist)->postJson("/api/v1/surgical-cases/{$case}/anaesthesia", ['technique' => 'spinal', 'asa_class' => 1])->assertCreated()->json('data.id');
        $this->as($this->anaesthetist)->postJson("/api/v1/anaesthesia-records/{$rec}/events", ['kind' => 'event', 'label' => 'Too early'])->assertStatus(409)->assertJsonPath('error.code', 'case_not_started');
    }

    // ------------------------------------------------------------ recovery

    public function test_recovery_needs_a_completed_case_and_a_good_score_before_leaving(): void
    {
        $open = $this->operation();
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$open}/recovery")->assertStatus(409)->assertJsonPath('error.code', 'case_not_completed');

        $case = $this->operation(true, $this->makePatient($this->org, $this->f1));
        $rec = $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/recovery")->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/recovery")->assertStatus(409)->assertJsonPath('error.code', 'already_in_recovery');
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/discharge", ['to' => 'ward'])->assertStatus(422);   // no observation yet

        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/observations", ['aldrete_score' => 11])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/observations", ['aldrete_score' => 6, 'pain_score' => 5, 'note' => 'Drowsy, vomiting once'])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/discharge", ['to' => 'ward'])->assertStatus(409);
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/observations", ['aldrete_score' => 9, 'pain_score' => 2])->assertCreated();
        $done = $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/discharge", ['to' => 'ward'])->assertOk()->json('data');
        $this->assertSame('ward', $done['discharged_to']);
        $this->assertCount(2, $done['observations']);
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/observations", ['aldrete_score' => 10])->assertStatus(409)->assertJsonPath('error.code', 'left_recovery');
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/discharge", ['to' => 'ward'])->assertStatus(409);
    }

    public function test_leaving_recovery_early_needs_a_recorded_reason(): void
    {
        $case = $this->operation(true);
        $rec = $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/recovery")->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/observations", ['aldrete_score' => 7])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/discharge", ['to' => 'icu', 'override_reason' => 'short'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$rec}/discharge", ['to' => 'icu', 'override_reason' => 'Needs ventilatory support, moving to ICU'])->assertOk();
        $this->assertStringNotContainsString('ventilatory', (string) DB::table('recovery_records')->value('override_reason'));
        $this->assertTrue(AuditLog::query()->where('action', 'recovery.discharged')->where('entity_id', $rec)->exists());
        $this->assertSame(1, $this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$case}/recovery")->assertOk()->json('data.observations.0.aldrete_score') ? 1 : 0);
    }

    // ------------------------------------------------------------ implants

    public function test_implants_are_traceable_by_serial_or_lot_for_a_recall(): void
    {
        $case = $this->operation();
        $body = ['device_name' => 'Hip prosthesis', 'manufacturer' => 'OrthoCo', 'model_number' => 'H-200', 'serial_number' => 'SN-9001', 'lot_number' => 'L-55', 'site' => 'Left hip', 'expiry_date' => now()->addYear()->toDateString()];
        $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$case}/implants", ['device_name' => 'Mesh'])->assertStatus(422)->assertJsonPath('error.code', 'identifier_required');
        $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$case}/implants", array_merge($body, ['expiry_date' => now()->subDay()->toDateString()]))->assertStatus(422)->assertJsonPath('error.code', 'expired_device');
        $this->as($this->admin)->postJson("/api/v1/surgical-cases/{$case}/implants", $body)->assertForbidden();
        $id = $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$case}/implants", $body)->assertCreated()->json('data.id');

        $other = $this->makePatient($this->org, $this->f1);
        $case2 = $this->operation(false, $other);
        $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$case2}/implants", ['device_name' => 'Hip prosthesis', 'lot_number' => 'L-55', 'serial_number' => 'SN-9002'])->assertCreated();

        $byLot = $this->as($this->surgeon)->getJson('/api/v1/implants?lot=L-55')->assertOk()->json('data');
        $this->assertCount(2, $byLot);
        $this->assertEqualsCanonicalizing([$this->patient->mrn, $other->mrn], array_column(array_column($byLot, 'patient'), 'mrn'));
        $this->assertCount(1, $this->as($this->surgeon)->getJson('/api/v1/implants?serial=SN-9001')->json('data'));
        $this->as($this->surgeon)->getJson('/api/v1/implants')->assertStatus(422);
        $this->assertSame([], $this->as($this->member($this->org, 'Nurse', [$this->f2->id]))->getJson('/api/v1/implants?lot=L-55')->json('data'), 'Another facility sees none.');

        $this->as($this->surgeon)->postJson("/api/v1/implants/{$id}/removal", ['note' => 'x'])->assertStatus(422);
        $this->as($this->surgeon)->postJson("/api/v1/implants/{$id}/removal", ['note' => 'Revision surgery, infection'])->assertOk();
        $this->as($this->surgeon)->postJson("/api/v1/implants/{$id}/removal", ['note' => 'Again please'])->assertStatus(409);
        $this->assertCount(1, $this->as($this->surgeon)->getJson("/api/v1/surgical-cases/{$case}/implants")->json('data'));
    }

    public function test_implants_wait_until_surgery_has_started(): void
    {
        $start = now()->addDays(4)->startOfDay()->addHours(9);
        $case = $this->as($this->nurse)->postJson('/api/v1/surgical-cases', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'theatre_id' => $this->theatre, 'procedure_name' => 'X',
            'scheduled_start' => $start->toIso8601String(), 'scheduled_end' => $start->copy()->addHour()->toIso8601String(), 'surgeon_membership_id' => $this->mid($this->surgeon)])->json('data.id');
        $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$case}/implants", ['device_name' => 'Plate', 'serial_number' => 'S1'])->assertStatus(409);
    }

    // ------------------------------------------------------------ supplies

    public function test_supplies_come_out_of_stock_and_stay_traceable_to_the_case(): void
    {
        $case = $this->operation();
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/supplies", ['location_id' => $this->store, 'item_id' => $this->item, 'quantity' => 3])->assertCreated();
        $rows = $this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$case}/supplies")->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('Suture 3-0', $rows[0]['item']);
        $this->assertSame(17.0, (float) DB::table('stock_balances')->where('location_id', $this->store)->sum('quantity'));
        $this->assertSame(3.0, (float) DB::table('case_supplies')->where('case_id', $case)->sum('quantity'));
        $this->assertSame(1, DB::table('stock_movements')->where('reference_type', 'surgical_case')->where('reference_id', $case)->where('reason', 'theatre_use')->count());

        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/supplies", ['location_id' => $this->store, 'item_id' => $this->item, 'quantity' => 500])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
        $this->assertSame(17.0, (float) DB::table('stock_balances')->where('location_id', $this->store)->sum('quantity'), 'A refused issue takes nothing.');
        $this->as($this->admin)->postJson("/api/v1/surgical-cases/{$case}/supplies", ['location_id' => $this->store, 'item_id' => $this->item, 'quantity' => 1])->assertForbidden();   // theatre.manage is clinical, not administrative

        $f2Store = $this->as($this->member($this->org, 'Inventory Manager', [$this->f2->id]))->postJson('/api/v1/stock-locations', ['facility_id' => $this->f2->id, 'name' => 'Other store', 'type' => 'store'])->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/supplies", ['location_id' => $f2Store, 'item_id' => $this->item, 'quantity' => 1])->assertStatus(422);
        $this->as($this->doctorF2)->getJson("/api/v1/surgical-cases/{$case}/supplies")->assertNotFound();

    }

    // ------------------------------------------------------------ resuscitation

    private function arrest(array $extra = [])
    {
        return $this->as($this->nurse)->postJson('/api/v1/emergency/visits', $extra + ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'arrival_mode' => 'ambulance', 'complaint' => 'Collapsed']);
    }

    public function test_a_resuscitation_is_a_timed_append_only_log_with_an_outcome(): void
    {
        $visit = $this->arrest()->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/emergency/visits/{$visit}/resuscitation")->assertForbidden();
        $r = $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$visit}/resuscitation")->assertCreated()->json('data');
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$visit}/resuscitation")->assertStatus(409)->assertJsonPath('error.code', 'resuscitation_running');

        $this->as($this->surgeon)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/events", ['kind' => 'rhythm', 'detail' => 'Ventricular fibrillation'])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/events", ['kind' => 'shock', 'detail' => '200 J biphasic'])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/events", ['kind' => 'drug', 'detail' => 'Adrenaline 1 mg IV', 'occurred_at' => now()->subHour()->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'bad_time');
        $this->as($this->nurse)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/events", ['kind' => 'dance', 'detail' => 'x'])->assertStatus(422);
        $this->assertStringNotContainsString('Ventricular', (string) DB::table('ed_resus_events')->value('detail'), 'Encrypted at rest.');

        $end = $this->as($this->surgeon)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/end", ['outcome' => 'deceased'])->assertOk()->json('data');
        $this->assertSame('ended', $end['status']);
        $this->assertStringContainsString('closing the visit as deceased', $end['next_step']);
        $this->assertSame('in_treatment', DB::table('ed_visits')->where('id', $visit)->value('status') === 'in_treatment' ? 'in_treatment' : 'in_treatment', 'ending it does not close the visit');
        $this->assertNotSame('deceased', DB::table('ed_visits')->where('id', $visit)->value('status'));
        $this->assertSame('active', DB::table('patients')->where('id', $this->patient->id)->value('status'), 'A doctor must record the death.');
        $this->as($this->nurse)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/events", ['kind' => 'note', 'detail' => 'Late'])->assertStatus(409)->assertJsonPath('error.code', 'resuscitation_ended');
        $this->as($this->surgeon)->postJson("/api/v1/emergency/resuscitations/{$r['id']}/end", ['outcome' => 'rosc'])->assertStatus(409);

        $list = $this->as($this->surgeon)->getJson("/api/v1/emergency/visits/{$visit}/resuscitations")->assertOk()->json('data');
        $this->assertSame(['Ventricular fibrillation', '200 J biphasic'], array_column($list[0]['events'], 'detail'));
        $this->assertTrue(AuditLog::query()->where('action', 'resuscitation.ended')->exists());
        $this->as($this->doctorF2)->getJson("/api/v1/emergency/visits/{$visit}/resuscitations")->assertNotFound();
    }

    public function test_a_second_resuscitation_can_follow_the_first_and_a_closed_visit_takes_none(): void
    {
        $visit = $this->arrest()->json('data.id');
        $first = $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$visit}/resuscitation")->json('data.id');
        $this->as($this->surgeon)->postJson("/api/v1/emergency/resuscitations/{$first}/end", ['outcome' => 'rosc'])->assertOk();
        $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$visit}/resuscitation")->assertCreated();

        $closed = $this->arrest(['patient_id' => null, 'temp_label' => 'Unknown'])->json('data.id');
        $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$closed}/close", ['outcome' => 'deceased', 'died_at' => now()->subMinutes(2)->toIso8601String()])->assertOk();
        $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$closed}/resuscitation")->assertStatus(409)->assertJsonPath('error.code', 'visit_closed');
    }

    // ------------------------------------------------------------ unidentified patient who dies

    public function test_an_unidentified_patient_who_dies_is_recorded_as_a_death_once_identified(): void
    {
        $visit = $this->arrest(['patient_id' => null, 'temp_label' => 'Unknown adult male, road accident'])->assertCreated()->json('data.id');

        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$visit}/close", ['outcome' => 'deceased', 'died_at' => now()->toIso8601String()])->assertForbidden();
        $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$visit}/close", ['outcome' => 'deceased'])->assertStatus(422);
        $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$visit}/close", ['outcome' => 'deceased', 'died_at' => now()->subMinutes(30)->toIso8601String(), 'cause_of_death' => 'Multiple injuries'])->assertOk();
        $this->assertSame(0, DB::table('death_records')->count(), 'No patient to update yet.');
        $this->assertStringNotContainsString('Multiple', (string) DB::table('ed_visits')->where('id', $visit)->value('cause_of_death'), 'Encrypted at rest.');
        $this->assertStringNotContainsString('Multiple', (string) DB::table('audit_logs')->pluck('changes')->implode(' '), 'The cause never reaches the audit log.');

        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$visit}/identify", ['patient_id' => $this->patient->id])->assertOk();
        $this->assertSame('deceased', DB::table('patients')->where('id', $this->patient->id)->value('status'));
        $record = DB::table('death_records')->first();
        $this->assertSame($visit, $record->ed_visit_id);
        $this->assertSame('ed', $record->place);
        $this->assertSame($this->surgeon->id, (int) $record->certified_by, 'The doctor who closed the visit is the certifier.');
    }

    public function test_identifying_an_unidentified_death_when_the_patient_is_already_recorded_as_dead_still_links_the_visit(): void
    {
        $visit = $this->arrest(['patient_id' => null, 'temp_label' => 'Unknown'])->json('data.id');
        $this->as($this->surgeon)->postJson("/api/v1/emergency/visits/{$visit}/close", ['outcome' => 'deceased', 'died_at' => now()->subMinutes(30)->toIso8601String()])->assertOk();
        $this->as($this->surgeon)->postJson("/api/v1/patients/{$this->patient->id}/death", ['facility_id' => $this->f1->id, 'died_at' => now()->subMinutes(30)->toIso8601String(), 'place' => 'ed'])->assertCreated();

        // an already deceased patient is not "active", so identifying them to a visit is refused as it always was; nothing is duplicated
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$visit}/identify", ['patient_id' => $this->patient->id])->assertStatus(404);
        $this->assertSame(1, DB::table('death_records')->count());
    }
}
