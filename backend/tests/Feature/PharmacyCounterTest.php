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
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** The counter in the books (ledger), discounts that need a supervisor, VAT, partial returns, and cash shifts. */
class PharmacyCounterTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $seller;

    private $supervisor;

    private $other;

    private $nurse;

    private $boss;

    private string $shelf;

    private string $ibuprofen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Counter Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->seller = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->supervisor = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->other = $this->member($this->org, 'Pharmacist', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->boss = $this->member($this->org, 'Organization Owner', [$this->f1->id]);
        $this->shelf = $this->as($this->seller)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->json('data.id');
        $this->ibuprofen = $this->as($this->seller)->postJson('/api/v1/medications', ['code' => 'IBU', 'generic_name' => 'Ibuprofen', 'form' => 'tablet', 'strength' => '400 mg', 'requires_prescription' => false, 'sale_price_minor' => 15000])->json('data.id');
        $this->inTenant($this->org, function () {
            $item = InventoryItem::query()->findOrFail(Medication::query()->findOrFail($this->ibuprofen)->inventory_item_id);
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => 'B1'], ['expiry_date' => now()->addYear()->format('Y-m-d')]);
            app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($this->shelf), '100', $batch, 'opening', $this->seller);
        });
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('supervisor:'.$this->supervisor->id);
        parent::tearDown();
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function sell(int $qty = 4, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->seller)->postJson('/api/v1/pharmacy/sales', $extra + ['location_id' => $this->shelf, 'payment_method' => 'cash', 'items' => [['medication_id' => $this->ibuprofen, 'quantity' => $qty]]]);
    }

    private function balance(string $account): int
    {
        $r = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')->where('a.code', $account)->selectRaw('coalesce(sum(l.debit_minor),0) as d, coalesce(sum(l.credit_minor),0) as c')->first();

        return (int) $r->d - (int) $r->c;
    }

    private function onShelf(): float
    {
        return (float) DB::table('stock_balances')->where('location_id', $this->shelf)->sum('quantity');
    }

    private function reconciled(): void
    {
        $this->assertTrue($this->as($this->boss)->getJson('/api/v1/finance/reconcile')->assertOk()->json('data.ok'));
    }

    // ------------------------------------------------------------ the books

    public function test_a_counter_sale_is_in_the_ledger_and_a_void_takes_it_out_again(): void
    {
        $id = $this->sell()->assertCreated()->json('data.id');   // 4 x 15,000 in cash
        $this->assertSame(60000, $this->balance('1000'), 'The takings are in the cash account.');
        $this->assertSame(-60000, $this->balance('4300'), 'Pharmacy revenue is a credit.');
        $this->reconciled();

        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$id}/void", ['reason' => 'Customer changed their mind', 'disposition' => 'restock', 'refund_method' => 'cash'])->assertOk();
        $this->assertSame(0, $this->balance('1000'));
        $this->assertSame(0, $this->balance('4300'));
        $this->reconciled();

        $card = $this->sell(2, ['payment_method' => 'bank_transfer', 'payment_reference' => 'TRF-1'])->json('data.id');
        $this->assertSame(30000, $this->balance('1010'), 'A transfer goes to the bank account, not the till.');
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$card}/void", ['reason' => 'Wrong item rung up', 'disposition' => 'restock', 'refund_method' => 'cash'])->assertOk();
        $this->assertSame(-30000, $this->balance('1000'), 'Paid by transfer but handed back in cash: the cash account is short, which is true.');
        $this->assertSame(30000, $this->balance('1010'));
        $this->reconciled();
    }

    // ------------------------------------------------------------ discounts and VAT

    public function test_a_discount_needs_a_reason_and_a_large_one_needs_a_supervisor(): void
    {
        $this->sell(4, ['discount_minor' => 3000])->assertStatus(422)->assertJsonPath('error.code', 'discount_reason_required');
        $this->sell(4, ['discount_minor' => 70000, 'discount_reason' => 'Bigger than the sale itself'])->assertStatus(422)->assertJsonPath('error.code', 'discount_too_large');

        $small = $this->sell(4, ['discount_minor' => 6000, 'discount_reason' => 'Loyalty customer discount'])->assertCreated()->json('data');   // exactly 10 percent: no approval
        $this->assertSame(54000, $small['total_minor']);
        $this->assertSame(6000, $small['discount_minor']);
        $this->assertNull(DB::table('dispensations')->where('id', $small['id'])->value('approved_by'));

        $big = ['discount_minor' => 12000, 'discount_reason' => 'Damaged packaging, manager agreed'];
        $this->sell(4, $big)->assertStatus(422)->assertJsonPath('error.code', 'supervisor_required');
        $sup = $this->membershipId($this->org, $this->supervisor);
        $this->sell(4, $big + ['supervisor_membership_id' => $sup, 'supervisor_password' => 'wrong-password'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_supervisor');
        $this->sell(4, $big + ['supervisor_membership_id' => $this->membershipId($this->org, $this->seller), 'supervisor_password' => self::PASSWORD])->assertStatus(422)->assertJsonPath('error.code', 'invalid_supervisor');
        $this->sell(4, $big + ['supervisor_membership_id' => $this->membershipId($this->org, $this->other), 'supervisor_password' => self::PASSWORD])->assertStatus(422)->assertJsonPath('error.code', 'invalid_supervisor');   // works at another facility
        $this->assertSame(0, (int) DB::table('dispensations')->where('discount_minor', 12000)->count(), 'Nothing was sold.');

        $ok = $this->sell(4, $big + ['supervisor_membership_id' => $sup, 'supervisor_password' => self::PASSWORD])->assertCreated()->json('data');
        $this->assertSame($this->supervisor->id, (int) DB::table('dispensations')->where('id', $ok['id'])->value('approved_by'));
        $this->assertTrue(AuditLog::query()->where('action', 'pharmacy.sale_discount')->where('entity_id', $ok['id'])->exists());
        $this->assertSame(48000, $ok['total_minor']);
        $this->assertSame(54000 + 48000, $this->balance('1000'));
        $this->assertSame(12000 + 6000, $this->balance('4900'), 'Discounts allowed are a debit.');
        $this->assertSame(120000, -$this->balance('4300'), 'Revenue is the price of the goods, before discount.');
        $this->reconciled();
    }

    public function test_supervisor_guesses_are_throttled(): void
    {
        $sup = $this->membershipId($this->org, $this->supervisor);
        $big = ['discount_minor' => 12000, 'discount_reason' => 'Damaged packaging, manager agreed', 'supervisor_membership_id' => $sup];
        for ($i = 0; $i < 5; $i++) {
            $this->sell(4, $big + ['supervisor_password' => "guess-{$i}"])->assertStatus(422);
        }
        $this->sell(4, $big + ['supervisor_password' => self::PASSWORD])->assertStatus(429)->assertJsonPath('error.code', 'supervisor_locked');
    }

    public function test_vat_is_added_when_the_hospital_charges_it_and_comes_off_again_on_a_void(): void
    {
        config(['salora.pharmacy.vat_percent' => 7.5]);
        $sale = $this->sell(4, ['discount_minor' => 6000, 'discount_reason' => 'Loyalty customer discount'])->assertCreated()->json('data');
        $this->assertSame(4050, $sale['vat_minor'], '7.5 percent of 54,000.');
        $this->assertSame(58050, $sale['total_minor']);
        $this->assertSame(-4050, $this->balance('2100'));
        $this->assertSame(58050, $this->balance('1000'));
        $receipt = $this->as($this->seller)->getJson("/api/v1/pharmacy/sales/{$sale['id']}/receipt")->json('data');
        $this->assertSame([60000, 6000, 4050, 58050], [$receipt['subtotal_minor'], $receipt['discount_minor'], $receipt['vat_minor'], $receipt['total_minor']]);

        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/void", ['reason' => 'Customer changed their mind', 'disposition' => 'restock', 'refund_method' => 'cash'])->assertOk()->assertJsonPath('data.void.refunded_minor', 58050);
        $this->assertSame(0, $this->balance('2100'));
        $this->assertSame(0, $this->balance('1000'));
        $this->assertSame(0, $this->balance('4900'));
        $this->reconciled();
    }

    // ------------------------------------------------------------ partial returns

    public function test_goods_can_be_brought_back_a_few_at_a_time_until_nothing_is_left(): void
    {
        $sale = $this->sell()->assertCreated()->json('data');
        $item = DB::table('dispensation_items')->where('dispensation_id', $sale['id'])->value('id');
        $ret = fn (array $b) => $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", $b + ['reason' => 'Customer returned unopened packs', 'disposition' => 'restock', 'refund_method' => 'cash']);

        $this->assertSame(96.0, $this->onShelf());
        $one = $ret(['lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertCreated()->json('data');
        $this->assertSame('RET-000001', $one['number']);
        $this->assertSame(15000, $one['refunded_minor']);
        $this->assertSame(97.0, $this->onShelf());
        $this->assertSame(15000, $one['sale']['returned_minor']);
        $this->assertSame('active', $one['sale']['status'], 'The sale stands; part of it came back.');

        $ret(['lines' => [['dispensation_item_id' => $item, 'quantity' => 4]]])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_returnable')->assertJsonPath('error.details.returnable', '3.000');
        $ret(['lines' => [['dispensation_item_id' => $item, 'quantity' => 3]], 'refund_method' => null])->assertStatus(422)->assertJsonPath('error.code', 'refund_method_required');
        $ret(['lines' => [['dispensation_item_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'quantity' => 1]]])->assertStatus(404);
        $ret(['lines' => [['dispensation_item_id' => $item, 'quantity' => 3]]])->assertCreated()->assertJsonPath('data.refunded_minor', 45000);
        $this->assertSame(100.0, $this->onShelf());
        $ret(['lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('error.code', 'exceeds_returnable');

        $this->assertSame(0, $this->balance('1000'));
        $this->assertSame(0, $this->balance('4300'));
        $this->reconciled();
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/void", ['reason' => 'Already fully returned', 'disposition' => 'restock', 'refund_method' => 'cash'])->assertStatus(409)->assertJsonPath('error.code', 'has_returns');
        $this->assertTrue(AuditLog::query()->where('action', 'pharmacy.sale_returned')->exists());

        // a return row cannot be rewritten
        $this->expectException(QueryException::class);
        DB::table('dispensation_returns')->update(['reason' => 'changed']);
    }

    public function test_returns_share_the_discount_and_vat_and_the_last_one_takes_the_remainder(): void
    {
        config(['salora.pharmacy.vat_percent' => 7.5]);
        $sale = $this->sell(4, ['discount_minor' => 6000, 'discount_reason' => 'Loyalty customer discount'])->json('data');   // pays 58,050
        $item = DB::table('dispensation_items')->where('dispensation_id', $sale['id'])->value('id');
        $ret = fn (int $q) => $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", ['reason' => 'Customer returned packs', 'disposition' => 'restock', 'refund_method' => 'cash', 'lines' => [['dispensation_item_id' => $item, 'quantity' => $q]]]);

        // one pack: 15,000 less 1,500 of discount plus 1,012.5 (rounded 1,013) of VAT
        $first = $ret(1)->assertCreated()->json('data');
        $this->assertSame(14513, $first['refunded_minor']);
        $last = $ret(3)->assertCreated()->json('data');
        $this->assertSame(58050 - 14513, $last['refunded_minor'], 'The last return takes whatever is left of the payment.');
        $this->assertSame(58050, array_sum(DB::table('dispensation_returns')->pluck('refunded_minor')->map(fn ($x) => (int) $x)->all()));
        $this->assertSame(0, $this->balance('1000'));
        $this->assertSame(0, $this->balance('2100'));
        $this->assertSame(0, $this->balance('4300'));
        $this->assertSame(0, $this->balance('4900'));
        $this->reconciled();
    }

    public function test_a_write_off_return_keeps_the_stock_out_and_old_sales_cannot_be_returned(): void
    {
        $sale = $this->sell()->json('data');
        $item = DB::table('dispensation_items')->where('dispensation_id', $sale['id'])->value('id');
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", ['reason' => 'Opened pack, not resellable', 'disposition' => 'write_off', 'refund_method' => 'cash', 'lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertCreated();
        $this->assertSame(96.0, $this->onShelf());

        $this->as($this->nurse)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", ['reason' => 'Not allowed to do this', 'disposition' => 'restock', 'lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertForbidden();
        $this->as($this->other)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", ['reason' => 'Other facility pharmacist', 'disposition' => 'restock', 'lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertNotFound();
        config(['salora.pharmacy.otc_void_window_hours' => 0]);
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", ['reason' => 'Too late to bring back', 'disposition' => 'restock', 'refund_method' => 'cash', 'lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertStatus(409)->assertJsonPath('error.code', 'void_window_passed');
    }

    public function test_a_void_can_be_made_to_need_a_supervisor(): void
    {
        config(['salora.pharmacy.void_requires_supervisor' => true]);
        $id = $this->sell()->json('data.id');
        $body = ['reason' => 'Customer changed their mind', 'disposition' => 'restock', 'refund_method' => 'cash'];
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$id}/void", $body)->assertStatus(422)->assertJsonPath('error.code', 'supervisor_required');
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$id}/void", $body + ['supervisor_membership_id' => $this->membershipId($this->org, $this->supervisor), 'supervisor_password' => self::PASSWORD])->assertOk();
        $this->assertSame($this->supervisor->id, (int) DB::table('dispensation_voids')->value('approved_by'));
    }

    // ------------------------------------------------------------ cash shifts

    public function test_a_shift_adds_up_the_drawer_and_a_difference_needs_an_explanation(): void
    {
        $shift = $this->as($this->seller)->postJson('/api/v1/pharmacy/shifts', ['facility_id' => $this->f1->id, 'opening_float_minor' => 100000])->assertCreated()->json('data');
        $this->as($this->seller)->postJson('/api/v1/pharmacy/shifts', ['facility_id' => $this->f1->id, 'opening_float_minor' => 5])->assertStatus(409)->assertJsonPath('error.code', 'shift_open');
        $this->assertSame($shift['id'], $this->as($this->seller)->getJson("/api/v1/pharmacy/shifts/current?facility_id={$this->f1->id}")->json('data.id'));
        $this->assertNull($this->as($this->supervisor)->getJson("/api/v1/pharmacy/shifts/current?facility_id={$this->f1->id}")->json('data'), 'Each person has their own drawer.');

        $this->sell(4)->assertCreated();                                                              // +60,000 cash
        $this->sell(2, ['payment_method' => 'card_pos', 'payment_reference' => 'POS-1'])->assertCreated();   // card: not in the drawer
        $cash2 = $this->sell(1)->json('data.id');                                                    // +15,000 cash
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$cash2}/void", ['reason' => 'Rung up by mistake', 'disposition' => 'restock', 'refund_method' => 'cash'])->assertOk();   // -15,000

        $cur = $this->as($this->seller)->getJson("/api/v1/pharmacy/shifts/current?facility_id={$this->f1->id}")->json('data');
        $this->assertSame(160000, $cur['expected_cash_minor'], '100,000 float + 60,000 + 15,000 - 15,000');
        $this->assertSame(3, $cur['sales_count']);

        $this->as($this->supervisor)->postJson("/api/v1/pharmacy/shifts/{$shift['id']}/close", ['counted_cash_minor' => 160000])->assertForbidden();
        $this->as($this->seller)->postJson("/api/v1/pharmacy/shifts/{$shift['id']}/close", ['counted_cash_minor' => 150000])->assertStatus(422)->assertJsonPath('error.code', 'variance_note_required')->assertJsonPath('error.details.variance_minor', -10000);
        $closed = $this->as($this->seller)->postJson("/api/v1/pharmacy/shifts/{$shift['id']}/close", ['counted_cash_minor' => 150000, 'note' => 'Gave wrong change twice'])->assertOk()->json('data');
        $this->assertSame([160000, -10000, 'closed'], [$closed['expected_cash_minor'], $closed['variance_minor'], $closed['status']]);
        $this->as($this->seller)->postJson("/api/v1/pharmacy/shifts/{$shift['id']}/close", ['counted_cash_minor' => 1])->assertStatus(409)->assertJsonPath('error.code', 'shift_closed');
        $this->assertTrue(AuditLog::query()->where('action', 'cash_shift.closed')->exists());

        $this->as($this->seller)->postJson('/api/v1/pharmacy/shifts', ['facility_id' => $this->f1->id, 'opening_float_minor' => 0])->assertCreated();   // a closed shift frees the drawer
        $this->assertCount(2, $this->as($this->seller)->getJson('/api/v1/pharmacy/shifts')->json('data'));
        $this->assertCount(1, $this->as($this->seller)->getJson('/api/v1/pharmacy/shifts?status=closed')->json('data'));
        $this->as($this->other)->postJson('/api/v1/pharmacy/shifts', ['facility_id' => $this->f1->id, 'opening_float_minor' => 0])->assertNotFound();
        $this->as($this->nurse)->postJson('/api/v1/pharmacy/shifts', ['facility_id' => $this->f1->id, 'opening_float_minor' => 0])->assertForbidden();
    }

    public function test_a_hospital_can_require_an_open_shift_before_selling(): void
    {
        config(['salora.pharmacy.require_open_shift' => true]);
        $this->sell()->assertStatus(409)->assertJsonPath('error.code', 'shift_required');
        $this->as($this->seller)->postJson('/api/v1/pharmacy/shifts', ['facility_id' => $this->f1->id, 'opening_float_minor' => 0])->assertCreated();
        $this->sell()->assertCreated();
        $this->assertNotNull(DB::table('dispensations')->value('shift_id'));
        $this->sell(1, [], $this->supervisor)->assertStatus(409)->assertJsonPath('error.code', 'shift_required');
    }

    public function test_the_till_summary_counts_discounts_vat_and_returned_goods(): void
    {
        config(['salora.pharmacy.vat_percent' => 7.5]);
        $sale = $this->sell(4, ['discount_minor' => 6000, 'discount_reason' => 'Loyalty customer discount'])->json('data');
        $item = DB::table('dispensation_items')->where('dispensation_id', $sale['id'])->value('id');
        $this->as($this->seller)->postJson("/api/v1/pharmacy/sales/{$sale['id']}/return", ['reason' => 'One pack came back', 'disposition' => 'restock', 'refund_method' => 'cash', 'lines' => [['dispensation_item_id' => $item, 'quantity' => 1]]])->assertCreated();

        $s = $this->as($this->seller)->getJson('/api/v1/pharmacy/sales/summary')->json('data');
        $this->assertSame(58050, $s['gross_minor']);
        $this->assertSame(14513, $s['refunded_minor']);
        $this->assertSame(58050 - 14513, $s['net_minor']);
        $this->assertSame(6000, $s['discounts_minor']);
        $this->assertSame(4050, $s['vat_minor']);
    }
}
