<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class PharmacyTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $doctor;

    private $nurse;

    private $pharmacist;

    private $pharmacist2;

    private $patient;

    private string $shelf;      // pharmacy stock location at F1

    private string $paracetamol;

    private string $ibuprofen;  // over the counter

    private string $warfarin;

    private string $amoxicillin;

    private string $morphine;   // controlled

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Pharmacy Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->pharmacist = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->pharmacist2 = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);

        $this->shelf = $this->as($this->pharmacist)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->assertCreated()->json('data.id');
        $this->paracetamol = $this->med('PARA500', 'Paracetamol', 'tablet', '500 mg');
        $this->ibuprofen = $this->med('IBU400', 'Ibuprofen', 'tablet', '400 mg', ['requires_prescription' => false, 'sale_price_minor' => 15000]);
        $this->warfarin = $this->med('WAR5', 'Warfarin', 'tablet', '5 mg');
        $this->amoxicillin = $this->med('AMOX500', 'Amoxicillin', 'capsule', '500 mg');
        $this->morphine = $this->med('MOR10', 'Morphine', 'injection', '10 mg/mL', ['is_controlled' => true]);
    }

    private function as($user, $org = null)
    {
        return $this->actingAsMember($user, $org ?? $this->org);
    }

    private function med(string $code, string $name, string $form, string $strength, array $extra = []): string
    {
        return $this->as($this->pharmacist)->postJson('/api/v1/medications', array_merge(['code' => $code, 'generic_name' => $name, 'form' => $form, 'strength' => $strength], $extra))
            ->assertCreated()->json('data.id');
    }

    /** Receive stock of a formulary medication through the real ledger. */
    private function stock(string $medicationId, float $qty, string $expiry = '+1 year', string $batchNo = 'B1', ?string $location = null): InventoryBatch
    {
        return $this->inTenant($this->org, function () use ($medicationId, $qty, $expiry, $batchNo, $location) {
            $item = InventoryItem::query()->findOrFail(Medication::query()->findOrFail($medicationId)->inventory_item_id);
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => $batchNo], ['expiry_date' => now()->modify($expiry)->format('Y-m-d')]);

            return app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($location ?? $this->shelf), (string) $qty, $batch, 'opening', $this->pharmacist);
        });
    }

    private function onShelf(string $medicationId): float
    {
        return (float) DB::table('stock_balances')->where('item_id', Medication::query()->withoutGlobalScopes()->findOrFail($medicationId)->inventory_item_id)->where('location_id', $this->shelf)->sum('quantity');
    }

    private function encounter($patient = null, $facility = null): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => ($facility ?? $this->f1)->id])->assertCreated()->json('data.id');
    }

    /** @return array{0: string, 1: array<int,string>} prescription id and its item ids */
    private function prescribe(string $enc, array $items, array $extra = []): array
    {
        $rows = array_map(fn ($i) => $i + ['dose' => '1 unit', 'route' => 'oral', 'frequency' => 'twice daily'], $items);
        $res = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => $rows] + $extra + ['duplicate_override_reason' => 'Test setup: the same patient is prescribed the same medicine again.', 'interaction_override_reason' => 'Test setup: the pharmacist screens interactions at verification.'])->assertCreated();

        return [$res->json('data.id'), array_column($res->json('data.items'), 'id')];
    }

    private function verify(string $rx, array $extra = [])
    {
        return $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'approved'] + $extra);
    }

    private function dispense(string $rx, array $items, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/dispense", ['location_id' => $this->shelf, 'items' => $items] + $extra);
    }

    // ------------------------------------------------------------ formulary

    public function test_a_medication_creates_its_stock_item_and_ingredients(): void
    {
        $med = $this->as($this->pharmacist)->getJson('/api/v1/medications?q=paraceta')->assertOk()->json('data.0');
        $this->assertSame(['paracetamol'], array_column($med['ingredients'], 'name'), 'Ingredient names are normalised to lower case.');
        $item = DB::table('inventory_items')->where('id', $med['inventory_item_id'])->first();
        $this->assertSame('medication', $item->type);
        $this->assertSame(1, (int) $item->track_expiry, 'Medicines are always expiry-tracked.');

        $this->as($this->pharmacist)->postJson('/api/v1/medications', ['code' => 'PARA500', 'generic_name' => 'Dup', 'form' => 'tablet'])->assertStatus(422);
        $this->as($this->pharmacist)->postJson('/api/v1/medications', ['code' => 'BAD1', 'generic_name' => 'Morphine OTC', 'form' => 'injection', 'is_controlled' => true, 'requires_prescription' => false])->assertStatus(422);
        $this->as($this->doctor)->postJson('/api/v1/medications', ['code' => 'X', 'generic_name' => 'X', 'form' => 'tablet'])->assertForbidden();
        $this->assertNotEmpty($this->as($this->doctor)->getJson('/api/v1/medications')->json('data'), 'Prescribers can browse the formulary.');
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson('/api/v1/medications')->assertForbidden();
    }

    public function test_interaction_rules_need_a_source_and_are_stored_as_one_pair(): void
    {
        $rule = ['ingredient_a' => 'Warfarin', 'ingredient_b' => 'Ibuprofen', 'severity' => 'major', 'description' => 'Increased bleeding risk with concurrent use.', 'source' => 'Hospital formulary committee 2026'];
        $this->as($this->pharmacist)->postJson('/api/v1/medication-interactions', array_diff_key($rule, ['source' => 1]))->assertStatus(422);
        $this->as($this->pharmacist)->postJson('/api/v1/medication-interactions', $rule)->assertCreated();
        $this->as($this->pharmacist)->postJson('/api/v1/medication-interactions', ['ingredient_a' => 'ibuprofen', 'ingredient_b' => 'WARFARIN'] + $rule)->assertStatus(422);
        $this->as($this->nurse)->postJson('/api/v1/medication-interactions', $rule)->assertForbidden();
    }

    // ------------------------------------------------------------ prescribing

    public function test_ingredient_level_allergy_screening_applies_to_formulary_items(): void
    {
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Amoxicillin', 'severity' => 'severe']));
        $enc = $this->encounter();

        // Typed as a brand name the free-text match would miss; the formulary ingredient does not.
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'Amoxil', 'medication_id' => $this->amoxicillin,
            'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'tds']]])->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
    }

    public function test_prescriptions_can_only_use_this_organizations_active_medications(): void
    {
        $b = $this->makeOrg('Org B', 'professional');
        $pharmB = $this->member($b, 'Pharmacist', [$this->makeFacility($b, 'FB')->id]);
        $foreign = $this->actingAsMember($pharmB, $b)->postJson('/api/v1/medications', ['code' => 'FOREIGN', 'generic_name' => 'Foreign', 'form' => 'tablet'])->json('data.id');
        $enc = $this->encounter();

        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'x', 'medication_id' => $foreign, 'dose' => '1', 'route' => 'oral', 'frequency' => 'od']]])->assertStatus(422);
        $this->as($this->pharmacist)->patchJson("/api/v1/medications/{$this->paracetamol}", ['is_active' => false])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'x', 'medication_id' => $this->paracetamol, 'dose' => '1', 'route' => 'oral', 'frequency' => 'od']]])->assertStatus(422);
    }

    // ------------------------------------------------------------ verification

    public function test_the_pharmacy_queue_and_roles(): void
    {
        [$rx] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol 500mg', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);

        $queue = $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/prescriptions')->assertOk()->json('data');
        $this->assertSame([$rx], array_column($queue, 'id'));
        $this->as($this->nurse)->getJson('/api/v1/pharmacy/prescriptions')->assertForbidden();
        $this->as($this->nurse)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'approved'])->assertForbidden();
        $this->as($this->admin ?? $this->member($this->org, 'Hospital Administrator'))->getJson('/api/v1/pharmacy/prescriptions')->assertForbidden();
    }

    public function test_free_text_items_must_be_linked_to_the_formulary_before_approval(): void
    {
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Panadol', 'quantity' => 10]]);

        $this->verify($rx)->assertStatus(422)->assertJsonPath('error.code', 'unmapped_items');
        $this->assertSame('info', $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rx}")->json('data.warnings.0.severity'));
        $this->verify($rx, ['mappings' => [['prescription_item_id' => $items[0], 'medication_id' => $this->paracetamol]]])->assertOk();
        $this->assertSame('verified', DB::table('prescriptions')->where('id', $rx)->value('status'));
        $this->assertSame($this->paracetamol, DB::table('prescription_items')->where('id', $items[0])->value('medication_id'));
        $this->verify($rx)->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    }

    public function test_rejection_needs_a_reason_and_blocks_dispensing(): void
    {
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $this->stock($this->paracetamol, 100);

        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'rejected'])->assertStatus(422);
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'rejected', 'notes' => 'Dose is ten times the usual maximum'])->assertOk();
        $this->assertSame('rejected', DB::table('prescriptions')->where('id', $rx)->value('status'));
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 1]])->assertStatus(409)->assertJsonPath('error.code', 'not_verified');
        $this->assertSame(100.0, $this->onShelf($this->paracetamol));
    }

    public function test_an_empty_interaction_table_flags_nothing_and_loaded_rules_are_enforced_by_severity(): void
    {
        $enc = $this->encounter();
        // The patient is already on warfarin (an earlier, verified prescription).
        [$rxW, $wItems] = $this->prescribe($enc, [['medication_name' => 'Warfarin', 'medication_id' => $this->warfarin, 'quantity' => 30, 'duration_days' => 30]]);
        $this->verify($rxW)->assertOk();

        [$rxI] = $this->prescribe($enc, [['medication_name' => 'Ibuprofen', 'medication_id' => $this->ibuprofen, 'quantity' => 10]]);
        $this->assertSame([], array_column($this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rxI}")->json('data.warnings'), 'type'), 'With no rules loaded nothing is flagged.');

        $rule = ['ingredient_a' => 'warfarin', 'ingredient_b' => 'ibuprofen', 'description' => 'Increased bleeding risk with concurrent use.', 'source' => 'Hospital formulary committee 2026'];
        $this->as($this->pharmacist)->postJson('/api/v1/medication-interactions', $rule + ['severity' => 'major'])->assertCreated();

        $warnings = $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rxI}")->json('data.warnings');
        $this->assertSame('interaction', $warnings[0]['type']);
        $this->assertSame('major', $warnings[0]['severity']);
        $this->verify($rxI)->assertStatus(409)->assertJsonPath('error.code', 'acknowledgement_required');
        $this->verify($rxI, ['acknowledge_warnings' => true])->assertOk();
        $this->assertSame('major', DB::table('prescription_verifications')->where('prescription_id', $rxI)->orderByDesc('created_at')->first()->warnings ? json_decode(DB::table('prescription_verifications')->where('prescription_id', $rxI)->value('warnings'), true)[0]['severity'] : null);

        // Contraindicated needs a written clinical reason.
        DB::table('medication_interactions')->update(['severity' => 'contraindicated']);
        [$rxC] = $this->prescribe($enc, [['medication_name' => 'Ibuprofen', 'medication_id' => $this->ibuprofen, 'quantity' => 10]]);
        $this->verify($rxC, ['acknowledge_warnings' => true])->assertStatus(409)->assertJsonPath('error.code', 'override_required');
        $this->verify($rxC, ['acknowledge_warnings' => true, 'override_reason' => 'short'])->assertStatus(409);
        $this->verify($rxC, ['acknowledge_warnings' => true, 'override_reason' => 'INR monitored twice weekly, consultant agreed.'])->assertOk();
        $this->assertSame('INR monitored twice weekly, consultant agreed.', AuditLog::query()->where('action', 'prescription.approved')->where('entity_id', $rxC)->value('justification'));
    }

    public function test_an_allergy_needs_an_override_to_approve(): void
    {
        $enc = $this->encounter();
        [$rx] = $this->prescribe($enc, [['medication_name' => 'Amoxicillin', 'medication_id' => $this->amoxicillin, 'quantity' => 21]]);
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'amoxicillin', 'severity' => 'severe']));   // recorded after prescribing

        $this->verify($rx, ['acknowledge_warnings' => true])->assertStatus(409)->assertJsonPath('error.code', 'override_required');
        $this->verify($rx, ['acknowledge_warnings' => true, 'override_reason' => 'Allergy label is historical; supervised first dose planned.'])->assertOk();
    }

    // ------------------------------------------------------------ dispensing and stock

    public function test_partial_then_full_dispensing_decrements_stock_and_completes_the_prescription(): void
    {
        $this->stock($this->paracetamol, 100);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 15]]);
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 5]])->assertStatus(409)->assertJsonPath('error.code', 'not_verified');
        $this->verify($rx)->assertOk();

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 5]])->assertCreated();
        $this->assertSame('verified', DB::table('prescriptions')->where('id', $rx)->value('status'), 'Partially dispensed prescriptions stay open.');
        $this->assertSame(95.0, $this->onShelf($this->paracetamol));

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 11]])->assertStatus(422)->assertJsonPath('error.code', 'over_dispense');
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 10]])->assertCreated();
        $this->assertSame('completed', DB::table('prescriptions')->where('id', $rx)->value('status'));
        $this->assertSame(85.0, $this->onShelf($this->paracetamol));
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 1]])->assertStatus(409);

        $this->assertTrue($this->as($this->pharmacist)->getJson('/api/v1/inventory/reconcile')->json('data.consistent'));
        $this->assertSame(2, DB::table('dispensations')->count());
        $this->assertCount(2, $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/dispensations?patient_id={$this->patient->id}")->json('data'));
        try {
            DB::table('dispensation_items')->update(['quantity' => 1]);
            $this->fail('Dispensing records must be immutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_dispensing_takes_the_earliest_expiry_first_and_never_expired_stock(): void
    {
        $dead = $this->stock($this->paracetamol, 50, '+1 year', 'DEAD');
        DB::table('inventory_batches')->where('id', $dead->id)->update(['expiry_date' => now()->subDay()->format('Y-m-d')]);
        $soon = $this->stock($this->paracetamol, 6, '+2 months', 'SOON');
        $late = $this->stock($this->paracetamol, 20, '+1 year', 'LATE');
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $this->verify($rx)->assertOk();

        $res = $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 10]])->assertCreated();
        $used = collect($res->json('data.items'))->mapWithKeys(fn ($i) => [InventoryBatch::query()->withoutGlobalScopes()->find($i['batch_id'])->batch_number => (float) $i['quantity']])->all();
        $this->assertSame(['SOON' => 6.0, 'LATE' => 4.0], $used);
        $this->assertSame(50.0, (float) DB::table('stock_balances')->where('batch_id', $dead->id)->value('quantity'), 'Expired stock is untouched.');
        $this->assertSame(16.0, (float) DB::table('stock_balances')->where('batch_id', $late->id)->value('quantity'));
    }

    public function test_insufficient_stock_dispenses_nothing(): void
    {
        $this->stock($this->paracetamol, 4);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $this->verify($rx)->assertOk();

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 10]])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock')->assertJsonPath('error.details.available', '4.000');
        $this->assertSame(0, DB::table('dispensations')->count());
        $this->assertSame(0, DB::table('stock_movements')->where('reason', 'dispense')->count());
        $this->assertSame(4.0, $this->onShelf($this->paracetamol));
        $this->assertSame('verified', DB::table('prescriptions')->where('id', $rx)->value('status'));
    }

    public function test_a_multi_item_dispense_is_all_or_nothing(): void
    {
        $this->stock($this->paracetamol, 50);   // no amoxicillin on the shelf
        [$rx, $items] = $this->prescribe($this->encounter(), [
            ['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10],
            ['medication_name' => 'Amoxicillin', 'medication_id' => $this->amoxicillin, 'quantity' => 21],
        ]);
        $this->verify($rx)->assertOk();

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 10], ['prescription_item_id' => $items[1], 'quantity' => 21]])->assertStatus(409);
        $this->assertSame(50.0, $this->onShelf($this->paracetamol), 'The paracetamol must not leave the shelf when the amoxicillin could not be supplied.');
        $this->assertSame(0, DB::table('dispensation_items')->count());
    }

    public function test_dispensing_location_must_belong_to_the_pharmacy_and_the_quantity_must_be_known(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');
        $otherShelf = $this->as($this->member($this->org, 'Hospital Administrator'))->postJson('/api/v1/stock-locations', ['facility_id' => $f2->id, 'name' => 'Other shelf', 'type' => 'pharmacy'])->json('data.id');
        $this->stock($this->paracetamol, 50, '+1 year', 'B1', $otherShelf);
        $this->stock($this->paracetamol, 50);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $this->verify($rx)->assertOk();

        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/dispense", ['location_id' => $otherShelf, 'items' => [['prescription_item_id' => $items[0], 'quantity' => 1]]])->assertNotFound();
        $this->assertSame(0, DB::table('dispensations')->count());

        [$rx2, $items2] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol]]);   // no quantity prescribed
        $this->verify($rx2)->assertOk();
        $this->dispense($rx2, [['prescription_item_id' => $items2[0], 'quantity' => 1]])->assertStatus(422)->assertJsonPath('error.code', 'quantity_not_specified');
    }

    public function test_an_allergy_recorded_after_verification_still_stops_the_supply(): void
    {
        $this->stock($this->amoxicillin, 30);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Amoxicillin', 'medication_id' => $this->amoxicillin, 'quantity' => 21]]);
        $this->verify($rx)->assertOk();
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'Amoxicillin', 'severity' => 'life_threatening']));

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 21]])->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $this->assertSame(30.0, $this->onShelf($this->amoxicillin));

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 21]], ['override_reason' => 'Consultant confirmed tolerance after allergy testing.'])->assertCreated();
        $log = AuditLog::query()->where('action', 'dispensation.allergy_override')->firstOrFail();
        $this->assertSame(1, $log->decodedChanges()['conflict_count']);
        $this->assertStringNotContainsString('Amoxicillin', $log->getRawOriginal('changes'));
    }

    public function test_controlled_medicines_need_a_valid_second_person(): void
    {
        $this->stock($this->morphine, 20);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Morphine', 'medication_id' => $this->morphine, 'quantity' => 4, 'duration_days' => 4]]);
        $this->verify($rx)->assertOk();
        $line = ['prescription_item_id' => $items[0], 'quantity' => 2];
        $mid = fn ($user) => $this->membershipId($this->org, $user);

        $pw = self::PASSWORD;
        $this->dispense($rx, [$line])->assertStatus(422)->assertJsonPath('error.code', 'witness_required');
        $this->dispense($rx, [$line + ['witness_membership_id' => $mid($this->pharmacist2)]])->assertStatus(422)->assertJsonPath('error.code', 'witness_required');   // an id alone is not a witness
        $this->dispense($rx, [$line + ['witness_membership_id' => $mid($this->pharmacist), 'witness_password' => $pw]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_witness');   // self
        $this->dispense($rx, [$line + ['witness_membership_id' => $mid($this->nurse), 'witness_password' => $pw]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_witness');          // not pharmacy staff
        $this->dispense($rx, [$line + ['witness_membership_id' => $mid($this->pharmacist2), 'witness_password' => 'wrong-password']])->assertStatus(422)->assertJsonPath('error.code', 'invalid_witness');
        $this->assertSame(20.0, $this->onShelf($this->morphine));
        $this->assertTrue(AuditLog::query()->where('action', 'dispensation.witness_failed')->exists());

        $this->dispense($rx, [$line + ['witness_membership_id' => $mid($this->pharmacist2), 'witness_password' => $pw]])->assertCreated();
        $this->assertSame($this->pharmacist2->id, (int) DB::table('dispensation_items')->value('witness_user_id'));
        $this->assertStringNotContainsString($pw, AuditLog::query()->get()->map(fn ($l) => $l->getRawOriginal('changes'))->implode(' '), 'Passwords never reach the audit log.');
    }

    public function test_the_queue_and_the_prescription_name_the_patient_and_show_what_is_left_to_give(): void
    {
        $this->stock($this->paracetamol, 50);
        $this->stock($this->morphine, 20);
        [$rx, $items] = $this->prescribe($this->encounter(), [
            ['medication_name' => 'Paracetamol 500mg', 'medication_id' => $this->paracetamol, 'quantity' => 10],
            ['medication_name' => 'Morphine', 'medication_id' => $this->morphine, 'quantity' => 4, 'duration_days' => 4],
            ['medication_name' => 'Free text cough syrup', 'quantity' => 1],
        ]);

        $row = $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/prescriptions')->assertOk()->json('data.0');
        $this->assertSame($this->patient->fullName(), $row['patient']['name']);
        $this->assertSame(['id', 'mrn', 'name', 'date_of_birth', 'sex'], array_keys($row['patient']), 'Only the identity card, nothing clinical.');
        $this->assertSame(3, $row['item_count']);

        $shown = $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rx}")->assertOk()->json('data');
        $this->assertSame($this->patient->fullName(), $shown['patient']['name']);
        $byId = array_column($shown['item_state'], null, 'id');
        $this->assertTrue($byId[$items[0]]['mapped']);
        $this->assertFalse($byId[$items[0]]['is_controlled']);
        $this->assertSame('Paracetamol', $byId[$items[0]]['medication']['generic_name']);
        $this->assertSame(10.0, (float) $byId[$items[0]]['remaining']);
        $this->assertTrue($byId[$items[1]]['is_controlled']);
        $this->assertFalse($byId[$items[2]]['mapped'], 'A free-text item must be linked to the formulary before approval.');
        $this->assertNull($byId[$items[2]]['medication']);

        $this->verify($rx, ['mappings' => [['prescription_item_id' => $items[2], 'medication_id' => $this->ibuprofen]]])->assertOk();
        $this->stock($this->ibuprofen, 5);
        $witness = ['witness_membership_id' => $this->membershipId($this->org, $this->pharmacist2), 'witness_password' => self::PASSWORD];
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 4], ['prescription_item_id' => $items[1], 'quantity' => 1] + $witness])->assertCreated();
        $after = array_column($this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rx}")->json('data.item_state'), null, 'id');
        $this->assertSame(6.0, (float) $after[$items[0]]['remaining']);
        $this->assertSame(4.0, (float) $after[$items[0]]['dispensed']);
        $this->assertSame(3.0, (float) $after[$items[1]]['remaining']);
    }

    public function test_the_witness_list_is_other_active_pharmacy_staff_at_the_location_and_nobody_else(): void
    {
        $outsider = $this->member($this->org, 'Pharmacist', []);                               // no facility
        $f2 = $this->makeFacility($this->org, 'F2');
        $elsewhere = $this->member($this->org, 'Pharmacist', [$f2->id]);
        $suspended = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        DB::table('organization_memberships')->where('id', $this->membershipId($this->org, $suspended))->update(['status' => 'suspended']);

        $names = array_column($this->as($this->pharmacist)->getJson('/api/v1/pharmacy/witnesses?location_id='.$this->shelf)->assertOk()->json('data'), 'name');
        // The organization owner holds every permission at every facility, so the server accepts them as a witness too: the list says exactly what the server would accept.
        $this->assertEqualsCanonicalizing([$this->pharmacist2->name, 'Pharmacy Org Owner'], $names, 'Not the pharmacist themself, not a nurse, not someone at another facility, not a suspended person.');
        $row = collect($this->as($this->pharmacist)->getJson('/api/v1/pharmacy/witnesses?location_id='.$this->shelf)->json('data'))->firstWhere('name', $this->pharmacist2->name);
        $this->assertSame(['membership_id', 'name'], array_keys($row), 'Nothing else about the person is sent.');
        $this->assertSame($this->membershipId($this->org, $this->pharmacist2), $row['membership_id']);

        $this->as($this->nurse)->getJson('/api/v1/pharmacy/witnesses?location_id='.$this->shelf)->assertForbidden();
        $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/witnesses')->assertStatus(422);
        $this->as($elsewhere)->getJson('/api/v1/pharmacy/witnesses?location_id='.$this->shelf)->assertNotFound();      // a location at a facility they do not work at
    }

    public function test_prescriptions_can_be_cancelled_until_dispensing_starts(): void
    {
        $this->stock($this->paracetamol, 50);
        $enc = $this->encounter();
        [$rx1] = $this->prescribe($enc, [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $this->verify($rx1)->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$rx1}/cancel", ['reason' => 'Changed treatment plan'])->assertOk();
        $this->assertSame('cancelled', DB::table('prescriptions')->where('id', $rx1)->value('status'));

        [$rx2, $items2] = $this->prescribe($enc, [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $this->verify($rx2)->assertOk();
        $this->dispense($rx2, [['prescription_item_id' => $items2[0], 'quantity' => 3]])->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$rx2}/cancel", ['reason' => 'Too late now'])->assertStatus(422);
    }

    public function test_any_doctor_here_can_stop_a_medicine_after_it_was_given_out(): void
    {
        $this->stock($this->paracetamol, 50);
        $this->stock($this->amoxicillin, 50);
        $enc = $this->encounter();
        [$rx, $items] = $this->prescribe($enc, [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10], ['medication_name' => 'Amoxicillin', 'medication_id' => $this->amoxicillin, 'quantity' => 10]]);
        $this->verify($rx)->assertOk();
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 10], ['prescription_item_id' => $items[1], 'quantity' => 4]])->assertCreated();

        $colleague = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $stop = fn ($user, $item, $reason = 'Rash after the second capsule') => $this->as($user)->postJson("/api/v1/prescription-items/{$item}/stop", ['reason' => $reason]);
        $stop($this->pharmacist, $items[1])->assertForbidden();
        $stop($this->member($this->org, 'Doctor', [$this->makeFacility($this->org, 'F9')->id]), $items[1])->assertNotFound();
        $stop($colleague, $items[1], 'no')->assertStatus(422);
        $done = $stop($colleague, $items[1])->assertOk()->json('data');
        $this->assertSame([$colleague->name, 'Rash after the second capsule', false], [$done['items'][1]['stopped_by_name'], $done['items'][1]['stop_reason'], $done['items'][1]['is_current']]);
        $this->assertTrue($done['items'][0]['is_current'], 'The other medicine goes on.');
        $this->assertSame('completed', $done['status'], 'What is left of the prescription was given out.');
        $stop($this->doctor, $items[1])->assertStatus(409)->assertJsonPath('error.code', 'already_stopped');
        $this->assertStringNotContainsString('Rash', (string) DB::table('prescription_items')->where('id', $items[1])->value('stop_reason'), 'Clinical text is encrypted.');
        $this->assertTrue(AuditLog::query()->where('action', 'prescription.medicine_stopped')->where('entity_id', $rx)->exists());

        // It no longer counts as something the patient takes, so it can be ordered again without a reason; the one that goes on cannot.
        $again = fn ($name, $id) => $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => $name, 'medication_id' => $id, 'dose' => '1', 'route' => 'oral', 'frequency' => 'daily']]]);
        $again('Amoxicillin', $this->amoxicillin)->assertCreated();
        $again('Paracetamol', $this->paracetamol)->assertStatus(409)->assertJsonPath('error.code', 'duplicate_therapy');
    }

    public function test_the_pharmacy_gives_out_no_more_of_a_stopped_medicine(): void
    {
        $this->stock($this->paracetamol, 50);
        $this->stock($this->amoxicillin, 50);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10], ['medication_name' => 'Something typed', 'quantity' => 10]]);
        $stop = fn ($item) => $this->as($this->doctor)->postJson("/api/v1/prescription-items/{$item}/stop", ['reason' => 'Not needed any more']);
        $stop($items[1])->assertOk()->assertJsonPath('data.status', 'issued');
        $this->assertSame(1, collect($this->as($this->pharmacist)->getJson('/api/v1/pharmacy/prescriptions')->json('data'))->firstWhere('id', $rx)['item_count']);
        $shown = $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rx}")->assertOk()->json('data');
        $this->assertSame([], $shown['warnings'], 'A stopped medicine is not screened.');
        $this->assertSame([false, true], array_column($shown['item_state'], 'stopped'));
        $this->verify($rx)->assertOk();
        $this->dispense($rx, [['prescription_item_id' => $items[1], 'quantity' => 1]])->assertStatus(409)->assertJsonPath('error.code', 'medicine_stopped');
        $this->assertSame(50.0, $this->onShelf($this->paracetamol));

        // Nothing was given out and nothing is left: the prescription is over and leaves the pharmacy's list.
        $stop($items[0])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertNull(collect($this->as($this->pharmacist)->getJson('/api/v1/pharmacy/prescriptions')->json('data'))->firstWhere('id', $rx));
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 1]])->assertStatus(409);
    }

    public function test_a_dose_from_before_a_medicine_was_stopped_can_still_be_written_down(): void
    {
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 10]]);
        $before = now()->subMinutes(30)->toIso8601String();
        $this->travel(1)->hours();
        $this->as($this->doctor)->postJson("/api/v1/prescription-items/{$items[0]}/stop", ['reason' => 'Fever is gone'])->assertOk();
        $give = fn (array $more) => $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$items[0]}/administrations", ['status' => 'given', 'dose_given' => '1 g'] + $more);
        $this->travel(5)->minutes();
        $give([])->assertStatus(409)->assertJsonPath('error.code', 'medicine_stopped');
        $give(['administered_at' => now()->toIso8601String()])->assertStatus(409);
        $give(['administered_at' => $before])->assertCreated();
    }

    public function test_nurses_can_administer_what_the_pharmacy_dispensed(): void
    {
        $this->stock($this->paracetamol, 50);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 4]]);
        $this->verify($rx)->assertOk();
        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 4]])->assertCreated();
        $this->assertSame('completed', DB::table('prescriptions')->where('id', $rx)->value('status'));

        $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$items[0]}/administrations", ['status' => 'given', 'dose_given' => '1 unit'])->assertCreated();
    }

    // ------------------------------------------------------------ over-the-counter sales

    public function test_over_the_counter_sales_are_restricted_and_priced(): void
    {
        $this->stock($this->ibuprofen, 40);
        $this->stock($this->paracetamol, 40);
        $this->stock($this->morphine, 5);
        $sale = fn (string $med, float $qty, array $extra = [], $user = null) => $this->as($user ?? $this->pharmacist)->postJson('/api/v1/pharmacy/sales',
            ['location_id' => $this->shelf, 'payment_method' => 'cash', 'items' => [['medication_id' => $med, 'quantity' => $qty]]] + $extra);

        $res = $sale($this->ibuprofen, 4)->assertCreated();
        $this->assertSame(60000, $res->json('data.total_minor'));   // 4 x 15,000 kobo, derived from the price snapshot
        $this->assertSame('otc', $res->json('data.type'));
        $this->assertNull($res->json('data.patient_id'), 'Anonymous walk-in sales are allowed.');
        $this->assertSame(36.0, $this->onShelf($this->ibuprofen));

        $sale($this->paracetamol, 1)->assertStatus(422)->assertJsonPath('error.code', 'prescription_required');
        $sale($this->morphine, 1)->assertStatus(422);
        $sale($this->ibuprofen, 1000)->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
        $sale($this->ibuprofen, 1, [], $this->nurse)->assertForbidden();

        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'ibuprofen', 'severity' => 'moderate']));
        $sale($this->ibuprofen, 1, ['patient_id' => $this->patient->id])->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $sale($this->ibuprofen, 1, ['patient_id' => $this->patient->id, 'override_reason' => 'Patient has taken it safely for years.'])->assertCreated();
    }

    // ------------------------------------------------------------ facility routing and isolation

    public function test_a_prescription_sent_to_another_pharmacy_is_handled_there_only(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');   // a separate pharmacy facility
        $pharmF2 = $this->member($this->org, 'Pharmacist', [$f2->id]);
        $shelfF2 = $this->as($pharmF2)->postJson('/api/v1/stock-locations', ['facility_id' => $f2->id, 'name' => 'Pharmacy 2', 'type' => 'pharmacy'])->json('data.id');
        $this->stock($this->paracetamol, 30, '+1 year', 'B9', $shelfF2);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 6]], ['dispensing_facility_id' => $f2->id]);

        $this->assertSame([], $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/prescriptions')->json('data'), 'The clinic pharmacy no longer sees it.');
        $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/prescriptions/{$rx}")->assertNotFound();
        $this->assertSame([$rx], array_column($this->as($pharmF2)->getJson('/api/v1/pharmacy/prescriptions')->json('data'), 'id'));

        $this->as($pharmF2)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'approved'])->assertOk();
        $this->as($pharmF2)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/dispense", ['location_id' => $shelfF2, 'items' => [['prescription_item_id' => $items[0], 'quantity' => 6]]])->assertCreated();
        $this->assertSame(24.0, (float) DB::table('stock_balances')->where('location_id', $shelfF2)->sum('quantity'));
    }

    public function test_pharmacy_data_is_invisible_to_other_organizations(): void
    {
        $this->stock($this->paracetamol, 30);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 6]]);
        $b = $this->makeOrg('Org B', 'professional');
        $fb = $this->makeFacility($b, 'FB');
        $pharmB = $this->member($b, 'Pharmacist', [$fb->id]);
        $shelfB = $this->actingAsMember($pharmB, $b)->postJson('/api/v1/stock-locations', ['facility_id' => $fb->id, 'name' => 'B shelf', 'type' => 'pharmacy'])->json('data.id');

        $this->actingAsMember($pharmB, $b)->getJson("/api/v1/pharmacy/prescriptions/{$rx}")->assertNotFound();
        $this->actingAsMember($pharmB, $b)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/verify", ['outcome' => 'approved'])->assertNotFound();
        $this->actingAsMember($pharmB, $b)->postJson("/api/v1/pharmacy/prescriptions/{$rx}/dispense", ['location_id' => $shelfB, 'items' => [['prescription_item_id' => $items[0], 'quantity' => 1]]])->assertNotFound();
        $this->assertSame([], $this->actingAsMember($pharmB, $b)->getJson('/api/v1/medications')->json('data'));
        $this->assertSame([], $this->actingAsMember($pharmB, $b)->getJson('/api/v1/pharmacy/dispensations')->json('data'));
    }

    // ------------------------------------------------------------ review findings

    public function test_guessing_a_colleagues_password_as_witness_is_throttled(): void
    {
        $this->stock($this->morphine, 20);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Morphine', 'medication_id' => $this->morphine, 'quantity' => 4, 'duration_days' => 4]]);
        $this->verify($rx)->assertOk();
        $line = ['prescription_item_id' => $items[0], 'quantity' => 1, 'witness_membership_id' => $this->membershipId($this->org, $this->pharmacist2)];

        foreach (range(1, 5) as $i) {
            $this->dispense($rx, [$line + ['witness_password' => "guess-{$i}"]])->assertStatus(422);
        }
        $this->dispense($rx, [$line + ['witness_password' => self::PASSWORD]])->assertStatus(429)->assertJsonPath('error.code', 'witness_locked');
        $this->assertSame(20.0, $this->onShelf($this->morphine));
    }

    public function test_two_items_with_the_same_name_cannot_hide_an_allergy(): void
    {
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'aspirin', 'severity' => 'severe']));
        $withAspirin = $this->med('COLD-A', 'Cold remedy A', 'tablet', '1 tab', ['ingredients' => [['name' => 'Paracetamol'], ['name' => 'Aspirin']]]);
        $without = $this->med('COLD-B', 'Cold remedy B', 'tablet', '1 tab', ['ingredients' => [['name' => 'Paracetamol']]]);
        $enc = $this->encounter();

        // Both items are typed as "Cold remedy"; only the first contains aspirin. The second must not overwrite the first when screening.
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [
            ['medication_name' => 'Cold remedy', 'medication_id' => $withAspirin, 'dose' => '1', 'route' => 'oral', 'frequency' => 'od'],
            ['medication_name' => 'Cold remedy', 'medication_id' => $without, 'dose' => '1', 'route' => 'oral', 'frequency' => 'od'],
        ]])->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
    }

    public function test_a_pharmacist_cannot_substitute_a_medicine_the_prescriber_chose(): void
    {
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Morphine', 'medication_id' => $this->morphine, 'quantity' => 2, 'duration_days' => 2]]);

        $this->verify($rx, ['mappings' => [['prescription_item_id' => $items[0], 'medication_id' => $this->paracetamol]]])->assertStatus(422)->assertJsonPath('error.code', 'substitution_not_allowed');
        $this->assertSame($this->morphine, DB::table('prescription_items')->where('id', $items[0])->value('medication_id'));
        $this->verify($rx, ['mappings' => [['prescription_item_id' => $items[0], 'medication_id' => $this->morphine]]])->assertOk();   // confirming the same medicine is fine
    }

    public function test_a_withdrawn_medicine_cannot_be_dispensed(): void
    {
        $this->stock($this->paracetamol, 20);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 5]]);
        $this->verify($rx)->assertOk();
        $this->as($this->pharmacist)->patchJson("/api/v1/medications/{$this->paracetamol}", ['is_active' => false])->assertOk();

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 5]])->assertStatus(422)->assertJsonPath('error.code', 'medication_inactive');
        $this->assertSame(20.0, $this->onShelf($this->paracetamol));
    }

    public function test_over_the_counter_allergy_overrides_are_audited(): void
    {
        $this->stock($this->ibuprofen, 10);
        $this->inTenant($this->org, fn () => $this->patient->allergies()->create(['allergen' => 'ibuprofen', 'severity' => 'moderate']));

        $this->as($this->pharmacist)->postJson('/api/v1/pharmacy/sales', ['location_id' => $this->shelf, 'payment_method' => 'cash', 'patient_id' => $this->patient->id,
            'override_reason' => 'Patient has taken it safely for years.', 'items' => [['medication_id' => $this->ibuprofen, 'quantity' => 1]]])->assertCreated();

        $log = AuditLog::query()->where('action', 'dispensation.allergy_override')->firstOrFail();
        $this->assertSame('Patient has taken it safely for years.', $log->justification);
        $this->assertStringNotContainsString('ibuprofen', $log->getRawOriginal('changes'));
    }

    public function test_microscopic_quantities_are_refused(): void
    {
        $this->stock($this->paracetamol, 20);
        [$rx, $items] = $this->prescribe($this->encounter(), [['medication_name' => 'Paracetamol', 'medication_id' => $this->paracetamol, 'quantity' => 5]]);
        $this->verify($rx)->assertOk();

        $this->dispense($rx, [['prescription_item_id' => $items[0], 'quantity' => 0.0004]])->assertStatus(422);
        $this->assertSame(0, DB::table('dispensations')->count());
    }
}
