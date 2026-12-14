<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Pharmacy\Models\Medication;
use App\Support\Database\AppendOnly;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Over-the-counter sales after the sale: numbering, payment record, history, receipt, void (restock / write-off), till summary. */
class PharmacySalesTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $pharmacist;

    private $pharmacist2;

    private $pharmacistF2;

    private $nurse;

    private $accountant;

    private $patient;

    private string $shelf;

    private string $ibuprofen;

    private string $vitC;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Sales Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->pharmacist = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->pharmacist2 = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->pharmacistF2 = $this->member($this->org, 'Pharmacist', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);

        $this->shelf = $this->as($this->pharmacist)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->assertCreated()->json('data.id');
        $this->ibuprofen = $this->med('IBU400', 'Ibuprofen', '400 mg', 15000);
        $this->vitC = $this->med('VITC', 'Vitamin C', '500 mg', 5000);
        $this->stock($this->ibuprofen, 40);
        $this->stock($this->vitC, 100);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function med(string $code, string $name, string $strength, ?int $price): string
    {
        return $this->as($this->pharmacist)->postJson('/api/v1/medications', ['code' => $code, 'generic_name' => $name, 'form' => 'tablet', 'strength' => $strength,
            'requires_prescription' => false, 'sale_price_minor' => $price])->assertCreated()->json('data.id');
    }

    private function stock(string $medicationId, float $qty, string $expiry = '+1 year', string $batchNo = 'B1'): InventoryBatch
    {
        return $this->inTenant($this->org, function () use ($medicationId, $qty, $expiry, $batchNo) {
            $item = InventoryItem::query()->findOrFail(Medication::query()->findOrFail($medicationId)->inventory_item_id);
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => $batchNo], ['expiry_date' => now()->modify($expiry)->format('Y-m-d')]);

            return app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($this->shelf), (string) $qty, $batch, 'opening', $this->pharmacist);
        });
    }

    private function onShelf(string $medicationId): float
    {
        return (float) DB::table('stock_balances')->where('item_id', Medication::query()->withoutGlobalScopes()->findOrFail($medicationId)->inventory_item_id)->where('location_id', $this->shelf)->sum('quantity');
    }

    private function sell(array $lines = null, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->pharmacist)->postJson('/api/v1/pharmacy/sales', $extra + ['location_id' => $this->shelf, 'payment_method' => 'cash',
            'items' => $lines ?? [['medication_id' => $this->ibuprofen, 'quantity' => 4]]]);
    }

    /** Dispensations are append-only; tests that simulate older data lift the protection for one statement. */
    private function rewrite(string $id, array $set): void
    {
        if (DB::getDriverName() === 'mysql') {
            // Lifting a trigger is DDL, which MySQL commits implicitly: it would end the test's own transaction. Production never lifts these triggers; SQLite runs these cases.
            $this->markTestSkipped('Simulating an older sale needs DDL inside the test transaction, which MySQL cannot roll back.');
        }
        AppendOnly::unprotect('dispensations');
        DB::table('dispensations')->where('id', $id)->update($set);
        AppendOnly::protect('dispensations');
    }

    private function void(string $id, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->pharmacist)->postJson("/api/v1/pharmacy/sales/{$id}/void", $extra + ['reason' => 'Customer changed their mind', 'disposition' => 'restock', 'refund_method' => 'cash']);
    }

    // ------------------------------------------------------------ making a sale

    public function test_a_sale_is_numbered_and_records_how_it_was_paid(): void
    {
        $one = $this->sell()->assertCreated();
        $this->assertSame('SALE-000001', $one->json('data.receipt_number'));
        $this->assertSame('SALE-000001', $one->json('data.sale_number'));
        $this->assertSame(60000, $one->json('data.total_minor'));
        $this->assertSame('cash', $one->json('data.payment_method'));
        $this->assertSame(60000, (int) DB::table('dispensations')->where('id', $one->json('data.id'))->value('paid_minor'));
        $this->assertSame('SALE-000002', $this->sell(null, ['payment_method' => 'card_pos', 'payment_reference' => 'POS-8841'])->assertCreated()->json('data.sale_number'));
    }

    public function test_payment_details_are_required_and_checked(): void
    {
        $this->sell(null, ['payment_method' => null])->assertStatus(422);
        $this->sell(null, ['payment_method' => 'cheque'])->assertStatus(422);
        $this->sell(null, ['payment_method' => 'card_pos'])->assertStatus(422)->assertJsonPath('error.code', 'payment_reference_required');
        $this->sell(null, ['payment_method' => 'bank_transfer', 'payment_reference' => '  '])->assertStatus(422);
        $this->assertSame(40.0, $this->onShelf($this->ibuprofen), 'Nothing was sold.');
        $this->assertSame(0, DB::table('dispensations')->count());
    }

    public function test_a_medicine_without_a_price_cannot_be_sold(): void
    {
        $free = $this->med('NOPRICE', 'Zinc', '20 mg', null);
        $this->stock($free, 10);
        $this->sell([['medication_id' => $free, 'quantity' => 1]])->assertStatus(422)->assertJsonPath('error.code', 'no_price');
        $this->assertSame(10.0, $this->onShelf($free));
    }

    // ------------------------------------------------------------ history and receipt

    public function test_sales_can_be_listed_filtered_and_opened(): void
    {
        $a = $this->sell()->json('data.id');
        $b = $this->sell([['medication_id' => $this->vitC, 'quantity' => 2]], ['patient_id' => $this->patient->id], $this->pharmacist2)->json('data.id');
        $this->void($a)->assertOk();

        $all = $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/sales')->assertOk()->json('data');
        $this->assertSame([$b, $a], array_column($all, 'id'), 'Newest first.');
        $this->assertSame(['active', 'voided'], array_column($all, 'status'));
        $this->assertSame(10000, $all[0]['total_minor']);

        $ids = fn (string $q) => array_column($this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales?{$q}")->assertOk()->json('data'), 'id');
        $this->assertSame([$a], $ids('status=voided'));
        $this->assertSame([$b], $ids('status=active'));
        $this->assertSame([$b], $ids("patient_id={$this->patient->id}"));
        $this->assertSame([$a], $ids('number=SALE-000001'));
        $this->assertSame([$b, $a], $ids('from='.now()->toDateString().'&to='.now()->toDateString()));
        $this->assertSame([], $ids('from='.now()->addDay()->toDateString()));
        $this->assertSame([$b], $this->as($this->pharmacist2)->getJson('/api/v1/pharmacy/sales?mine=1')->json('data.*.id'));

        $detail = $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales/{$a}")->assertOk()->json('data');
        $this->assertSame('Ibuprofen 400 mg', $detail['items'][0]['medication']);
        $this->assertSame('4.000', $detail['items'][0]['quantity']);
        $this->assertSame('voided', $detail['status']);
        $this->assertSame('Customer changed their mind', $detail['void']['reason']);

        $this->as($this->nurse)->getJson('/api/v1/pharmacy/sales')->assertForbidden();
        $this->as($this->pharmacistF2)->getJson("/api/v1/pharmacy/sales/{$a}")->assertNotFound();
        $this->assertSame([], $this->as($this->pharmacistF2)->getJson('/api/v1/pharmacy/sales')->json('data'));
    }

    public function test_the_receipt_is_built_from_the_stored_sale(): void
    {
        $id = $this->sell([['medication_id' => $this->ibuprofen, 'quantity' => 2], ['medication_id' => $this->vitC, 'quantity' => 3]], ['patient_id' => $this->patient->id,
            'payment_method' => 'bank_transfer', 'payment_reference' => 'TRF-1'])->assertCreated()->json('data.id');

        $r = $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales/{$id}/receipt")->assertOk()->json('data');
        $this->assertSame('otc_sale_receipt', $r['type']);
        $this->assertSame('SALE-000001', $r['number']);
        $this->assertSame('Sales Org', $r['seller']['organization']);
        $this->assertSame($this->patient->mrn, $r['customer']['mrn']);
        $this->assertSame(45000, $r['total_minor']);
        $this->assertSame(['Ibuprofen 400 mg' => 30000, 'Vitamin C 500 mg' => 15000], array_column($r['items'], 'line_total_minor', 'medication'));
        $this->assertSame('TRF-1', $r['payment']['reference']);
        $this->assertSame('active', $r['status']);
        $this->assertNotNull($r['served_by']);
        $this->assertTrue(AuditLog::query()->where('action', 'pharmacy.sale_receipt_viewed')->where('entity_id', $id)->exists());

        $anon = $this->sell()->json('data.id');
        $this->assertNull($this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales/{$anon}/receipt")->json('data.customer'));
        $this->as($this->pharmacistF2)->getJson("/api/v1/pharmacy/sales/{$id}/receipt")->assertNotFound();
    }

    public function test_a_sale_across_two_batches_is_one_receipt_line(): void
    {
        $this->stock($this->vitC, 5, '+6 months', 'EARLY');   // sold first (earlier expiry), then the rest from B1
        $id = $this->sell([['medication_id' => $this->vitC, 'quantity' => 8]])->assertCreated()->json('data.id');
        $this->assertGreaterThan(1, DB::table('dispensation_items')->where('dispensation_id', $id)->count());
        $items = $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales/{$id}/receipt")->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('8.000', $items[0]['quantity']);
        $this->assertSame(40000, $items[0]['line_total_minor']);
    }

    // ------------------------------------------------------------ voiding

    public function test_voiding_restocks_the_same_batches_and_records_the_refund(): void
    {
        $this->stock($this->vitC, 5, '+6 months', 'EARLY');
        $id = $this->sell([['medication_id' => $this->vitC, 'quantity' => 8]])->json('data.id');
        $before = DB::table('stock_balances')->where('location_id', $this->shelf)->get(['batch_id', 'quantity'])->mapWithKeys(fn ($r) => [$r->batch_id => (float) $r->quantity])->all();
        $this->assertSame(97.0, $this->onShelf($this->vitC));

        $res = $this->void($id, ['refund_method' => 'card_pos', 'refund_reference' => 'POS-REV-1'])->assertOk();
        $this->assertSame('voided', $res->json('data.status'));
        $this->assertSame(40000, $res->json('data.void.refunded_minor'));
        $this->assertSame('card_pos', $res->json('data.void.refund_method'));
        $this->assertSame(105.0, $this->onShelf($this->vitC), 'Every unit is back.');
        $this->assertNotSame($before, DB::table('stock_balances')->where('location_id', $this->shelf)->get(['batch_id', 'quantity'])->mapWithKeys(fn ($r) => [$r->batch_id => (float) $r->quantity])->all());

        // the ledger still agrees with the balances, and the original movements are untouched (a new row was added)
        $this->assertGreaterThan(0, DB::table('stock_movements')->where('reference_id', $id)->where('reason', 'sale_return')->count());
        $this->assertSame(DB::table('stock_movements')->where('reference_id', $id)->where('reason', 'sale')->count(), DB::table('stock_movements')->where('reference_id', $id)->where('reason', 'sale_return')->count(), 'Each sale movement has a matching return movement.');
        $this->as($this->pharmacist)->getJson('/api/v1/inventory/reconcile')->assertOk()->assertJsonPath('data.consistent', true);
        $log = AuditLog::query()->where('action', 'pharmacy.sale_voided')->where('entity_id', $id)->firstOrFail();
        $this->assertSame('Customer changed their mind', $log->justification);
    }

    public function test_a_sale_can_only_be_voided_once_and_the_database_agrees(): void
    {
        $id = $this->sell()->json('data.id');
        $this->void($id)->assertOk();
        $this->void($id)->assertStatus(409)->assertJsonPath('error.code', 'already_voided');
        $this->assertSame(40.0, $this->onShelf($this->ibuprofen), 'Stock is not returned twice.');

        $orgId = $this->org->id;
        $this->expectException(QueryException::class);
        DB::table('dispensation_voids')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $orgId, 'dispensation_id' => $id, 'reason' => 'again',
            'disposition' => 'restock', 'refunded_minor' => 0, 'voided_by' => 1, 'voided_at' => now()]);
    }

    public function test_a_write_off_keeps_the_stock_out(): void
    {
        $id = $this->sell()->json('data.id');
        $this->void($id, ['disposition' => 'write_off', 'reason' => 'Opened pack returned, not resellable'])->assertOk()->assertJsonPath('data.void.disposition', 'write_off');
        $this->assertSame(36.0, $this->onShelf($this->ibuprofen));
    }

    public function test_a_batch_that_has_expired_since_the_sale_can_only_be_written_off(): void
    {
        $this->stock($this->vitC, 3, '+2 days', 'SOON');
        $id = $this->sell([['medication_id' => $this->vitC, 'quantity' => 2]])->json('data.id');
        DB::table('inventory_batches')->where('batch_number', 'SOON')->update(['expiry_date' => now()->subDay()->format('Y-m-d')]);

        $before = $this->onShelf($this->vitC);
        $this->void($id)->assertStatus(422)->assertJsonPath('error.code', 'batch_expired');
        $this->assertSame($before, $this->onShelf($this->vitC), 'The failed void rolled back.');
        $this->assertSame(0, DB::table('dispensation_voids')->count());
        $this->void($id, ['disposition' => 'write_off'])->assertOk();
    }

    public function test_refund_details_are_needed_for_a_paid_sale(): void
    {
        $id = $this->sell(null, ['payment_method' => 'card_pos', 'payment_reference' => 'POS-1'])->json('data.id');
        $this->void($id, ['refund_method' => null])->assertStatus(422)->assertJsonPath('error.code', 'refund_method_required');
        $this->void($id, ['refund_method' => 'bank_transfer'])->assertStatus(422)->assertJsonPath('error.code', 'refund_reference_required');
        $this->void($id, ['reason' => 'x'])->assertStatus(422);
        $this->void($id, ['disposition' => 'maybe'])->assertStatus(422);
        $this->assertSame(36.0, $this->onShelf($this->ibuprofen));
        $this->void($id, ['refund_method' => 'bank_transfer', 'refund_reference' => 'TRF-REV'])->assertOk();
    }

    public function test_the_void_window_other_person_rule_and_permissions(): void
    {
        $id = $this->sell()->json('data.id');
        $this->void($id, [], $this->nurse)->assertForbidden();
        $this->void($id, [], $this->pharmacistF2)->assertNotFound();

        config(['salora.pharmacy.void_requires_other_person' => true]);
        $this->void($id)->assertStatus(403)->assertJsonPath('error.code', 'other_person_required');
        $this->assertSame(0, DB::table('dispensation_voids')->count());

        $this->rewrite($id, ['created_at' => now()->subHours(25)]);
        $this->void($id, [], $this->pharmacist2)->assertStatus(409)->assertJsonPath('error.code', 'void_window_passed');
        config(['salora.pharmacy.otc_void_window_hours' => 48]);
        $this->void($id, [], $this->pharmacist2)->assertOk();
    }

    public function test_only_over_the_counter_sales_can_be_voided_here(): void
    {
        $this->as($this->pharmacist)->postJson("/api/v1/pharmacy/sales/{$this->org->id}/void", ['reason' => 'nope here', 'disposition' => 'restock'])->assertNotFound();
        $id = $this->sell()->json('data.id');
        $this->rewrite($id, ['type' => 'prescription']);   // simulates a prescription dispensing
        $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales/{$id}")->assertNotFound();
    }

    public function test_a_sale_on_a_live_invoice_cannot_be_voided_until_the_invoice_is_voided(): void
    {
        $id = $this->sell(null, ['patient_id' => $this->patient->id])->json('data.id');
        $item = DB::table('dispensation_items')->where('dispensation_id', $id)->value('id');
        $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->assertCreated()->json('data.id');
        // (A counter sale cannot be billed through the API any more, because it was paid at the till; this is a sale billed before that rule existed.)
        DB::table('invoice_items')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $this->org->id, 'invoice_id' => $inv, 'source_type' => 'dispensation_item', 'source_id' => $item,
            'source_key' => 'dispensation_item:'.$item, 'category' => 'pharmacy', 'description' => 'Ibuprofen', 'quantity' => 4, 'unit_price_minor' => 15000, 'line_total_minor' => 60000, 'created_at' => now()]);

        $this->void($id)->assertStatus(409)->assertJsonPath('error.code', 'already_billed');
        $this->assertSame(36.0, $this->onShelf($this->ibuprofen));
        $this->assertSame(0, DB::table('dispensation_voids')->count());
    }

    // ------------------------------------------------------------ till summary

    public function test_the_till_summary_adds_up_takings_by_method_and_voids(): void
    {
        $this->sell();                                                                                     // 60,000 cash
        $this->sell([['medication_id' => $this->vitC, 'quantity' => 2]], ['payment_method' => 'card_pos', 'payment_reference' => 'P1']);   // 10,000 card
        $voided = $this->sell([['medication_id' => $this->vitC, 'quantity' => 4]])->json('data.id');       // 20,000 cash, then voided
        $this->void($voided)->assertOk();
        $other = $this->as($this->pharmacistF2);
        $stockF2 = $this->as($this->pharmacistF2)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f2->id, 'name' => 'F2 shelf', 'type' => 'pharmacy'])->json('data.id');
        $this->assertNotNull($stockF2);

        $s = $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/sales/summary')->assertOk()->json('data');
        $this->assertSame(now()->toDateString(), $s['date']);
        $this->assertSame(3, $s['sales_count']);
        $this->assertSame(1, $s['voided_count']);
        $this->assertSame(90000, $s['gross_minor']);
        $this->assertSame(20000, $s['refunded_minor']);
        $this->assertSame(70000, $s['net_minor']);
        $this->assertSame(['card_pos' => 10000, 'cash' => 60000], $s['by_payment_method_minor']);
        $this->assertSame(0, $s['sales_without_payment_record']);

        $tomorrow = $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/sales/summary?date='.now()->addDay()->toDateString())->json('data');
        $this->assertSame(0, $tomorrow['sales_count']);
        $this->assertSame(0, $this->as($this->pharmacistF2)->getJson('/api/v1/pharmacy/sales/summary')->json('data.sales_count'));
        $this->as($this->pharmacistF2)->getJson("/api/v1/pharmacy/sales/summary?facility_id={$this->f1->id}")->assertNotFound();
        $this->as($this->nurse)->getJson('/api/v1/pharmacy/sales/summary')->assertForbidden();
        unset($other);
    }

    public function test_sales_made_before_payments_were_recorded_are_counted_separately(): void
    {
        $id = $this->sell()->json('data.id');
        $this->rewrite($id, ['paid_minor' => null, 'payment_method' => null, 'sale_number' => null]);   // as if made before this release
        $s = $this->as($this->pharmacist)->getJson('/api/v1/pharmacy/sales/summary')->json('data');
        $this->assertSame(1, $s['sales_count']);
        $this->assertSame(1, $s['sales_without_payment_record']);
        $this->assertSame(0, $s['gross_minor']);
        $this->assertSame(60000, $this->as($this->pharmacist)->getJson("/api/v1/pharmacy/sales/{$id}")->json('data.total_minor'), 'Its total still comes from the items.');
    }

    public function test_an_older_sale_without_a_payment_record_can_still_be_voided(): void
    {
        $id = $this->sell()->json('data.id');
        $this->rewrite($id, ['paid_minor' => null, 'payment_method' => null, 'sale_number' => null]);

        $this->void($id, ['refund_method' => null])->assertStatus(422)->assertJsonPath('error.code', 'refund_method_required');
        $res = $this->void($id)->assertOk();
        $this->assertSame(60000, $res->json('data.void.refunded_minor'), 'The refund is taken from the items when no tender was recorded.');
        $this->assertSame(40.0, $this->onShelf($this->ibuprofen));
    }
}
