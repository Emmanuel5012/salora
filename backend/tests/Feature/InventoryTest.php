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
use Illuminate\Support\Str;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $manager;     // Inventory Manager: manages stock, creates requests and orders

    private $approver;    // Facility Manager: approves procurement

    private $admin;       // Hospital Administrator: holds both powers (separation-of-duties tests)

    private string $storeId;

    private string $itemId;

    private string $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Stores Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->manager = $this->member($this->org, 'Inventory Manager', [$this->f1->id]);
        $this->approver = $this->member($this->org, 'Facility Manager', [$this->f1->id]);
        $this->admin = $this->member($this->org, 'Hospital Administrator');

        $this->storeId = $this->as($this->manager)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Main store', 'type' => 'store'])->assertCreated()->json('data.id');
        $this->itemId = $this->as($this->manager)->postJson('/api/v1/inventory-items', ['code' => 'GLV-M', 'name' => 'Examination gloves (M)', 'unit' => 'box', 'reorder_level' => 10, 'track_expiry' => true])->assertCreated()->json('data.id');
        $this->supplierId = $this->as($this->manager)->postJson('/api/v1/suppliers', ['name' => 'MedSupply Ltd'])->assertCreated()->json('data.id');
    }

    private function as($user, $org = null)
    {
        return $this->actingAsMember($user, $org ?? $this->org);
    }

    /** Puts stock on a shelf through the real service (so the ledger is written). */
    private function stock(string $itemId, float $qty, string $expiry = '+1 year', string $batchNo = 'B1', ?string $locationId = null): InventoryBatch
    {
        return $this->inTenant($this->org, function () use ($itemId, $qty, $expiry, $batchNo, $locationId) {
            $item = InventoryItem::query()->findOrFail($itemId);
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => $batchNo], ['expiry_date' => now()->modify($expiry)->format('Y-m-d')]);

            return app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($locationId ?? $this->storeId), (string) $qty, $batch, 'opening', $this->manager);
        });
    }

    private function balance(string $batchId, ?string $locationId = null): float
    {
        return (float) DB::table('stock_balances')->where('batch_id', $batchId)->where('location_id', $locationId ?? $this->storeId)->value('quantity');
    }

    private function newPo(array $items = null, $user = null)
    {
        return $this->as($user ?? $this->manager)->postJson('/api/v1/purchase-orders', ['facility_id' => $this->f1->id, 'supplier_id' => $this->supplierId,
            'items' => $items ?? [['item_id' => $this->itemId, 'quantity' => 100, 'unit_cost_minor' => 25000]]]);
    }

    // ------------------------------------------------------------ catalogue

    public function test_catalogue_management_and_permissions(): void
    {
        $this->as($this->manager)->postJson('/api/v1/inventory-items', ['code' => 'GLV-M', 'name' => 'Dup', 'unit' => 'box'])->assertStatus(422);
        $this->as($this->manager)->postJson('/api/v1/inventory-items', ['code' => 'X1', 'name' => 'Medication', 'unit' => 'box', 'type' => 'medication'])->assertStatus(422);   // medications go through the formulary
        $this->as($this->manager)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Main store'])->assertStatus(422);
        $this->as($this->manager)->postJson('/api/v1/suppliers', ['name' => 'MedSupply Ltd'])->assertStatus(422);

        $doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->as($doctor)->postJson('/api/v1/inventory-items', ['code' => 'Z', 'name' => 'Z', 'unit' => 'box'])->assertForbidden();
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson('/api/v1/inventory-items')->assertForbidden();
        $this->assertCount(1, $this->as($this->manager)->getJson('/api/v1/inventory-items?q=gloves')->json('data'));
    }

    // ------------------------------------------------------------ procurement

    public function test_request_order_and_receipt_flow_with_separation_of_duties(): void
    {
        // Nobody approves their own request.
        $own = $this->as($this->admin)->postJson('/api/v1/purchase-requests', ['facility_id' => $this->f1->id, 'items' => [['item_id' => $this->itemId, 'quantity' => 50]]])->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/purchase-requests/{$own}/decision", ['decision' => 'approve'])->assertForbidden()->assertJsonPath('error.code', 'self_approval');

        $req = $this->as($this->manager)->postJson('/api/v1/purchase-requests', ['facility_id' => $this->f1->id, 'items' => [['item_id' => $this->itemId, 'quantity' => 100]]])->json('data.id');
        $this->as($this->manager)->postJson("/api/v1/purchase-requests/{$req}/decision", ['decision' => 'approve'])->assertForbidden();   // no procurement.approve
        $this->newPo(null)->assertCreated();   // sanity: ordering is independent of requests
        $this->as($this->manager)->postJson('/api/v1/purchase-orders', ['facility_id' => $this->f1->id, 'supplier_id' => $this->supplierId, 'request_id' => $req,
            'items' => [['item_id' => $this->itemId, 'quantity' => 100, 'unit_cost_minor' => 25000]]])->assertStatus(409)->assertJsonPath('error.code', 'request_not_approved');
        $this->as($this->approver)->postJson("/api/v1/purchase-requests/{$req}/decision", ['decision' => 'reject'])->assertStatus(422);   // reject needs a note
        $this->as($this->approver)->postJson("/api/v1/purchase-requests/{$req}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');

        $po = $this->as($this->manager)->postJson('/api/v1/purchase-orders', ['facility_id' => $this->f1->id, 'supplier_id' => $this->supplierId, 'request_id' => $req,
            'items' => [['item_id' => $this->itemId, 'quantity' => 100, 'unit_cost_minor' => 25000]]])->assertCreated();
        $this->assertSame('PO-', substr($po->json('data.po_number'), 0, 3));
        $this->assertSame(2500000, $po->json('data.total_minor'));
        $this->assertSame('ordered', DB::table('purchase_requests')->where('id', $req)->value('status'));
        $poId = $po->json('data.id');

        // The creator cannot approve their own order; a separate approver can; receiving needs approval first.
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertForbidden();
        $item = DB::table('purchase_order_items')->where('purchase_order_id', $poId)->value('id');
        $line = ['po_item_id' => $item, 'quantity' => 60, 'batch_number' => 'LOT-1', 'expiry_date' => now()->addYear()->format('Y-m-d')];
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [$line]])->assertStatus(409)->assertJsonPath('error.code', 'order_not_receivable');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        // Partial, then complete; over-receipt refused.
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [['quantity' => 150] + $line]])->assertStatus(422)->assertJsonPath('error.code', 'over_receipt');
        $grn = $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [$line]])->assertCreated();
        $this->assertSame('GRN-000001', $grn->json('data.grn_number'));
        $this->assertSame('partially_received', DB::table('purchase_orders')->where('id', $poId)->value('status'));
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/cancel")->assertStatus(409);   // goods already received

        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [['quantity' => 40, 'batch_number' => 'LOT-2'] + $line]])->assertCreated();
        $this->assertSame('received', DB::table('purchase_orders')->where('id', $poId)->value('status'));
        $this->assertSame(100.0, (float) DB::table('stock_balances')->where('item_id', $this->itemId)->sum('quantity'));
        $this->assertCount(2, $this->as($this->manager)->getJson("/api/v1/purchase-orders/{$poId}/receipts")->json('data'));
        $this->assertTrue($this->as($this->manager)->getJson('/api/v1/inventory/reconcile')->json('data.consistent'));
    }

    public function test_receiving_validates_expiry_batches_and_location(): void
    {
        $poId = $this->newPo()->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertOk();
        $item = DB::table('purchase_order_items')->where('purchase_order_id', $poId)->value('id');
        $base = ['po_item_id' => $item, 'quantity' => 10, 'batch_number' => 'L1'];

        // Expiry-tracked items must carry a future expiry; the failed receipt must leave nothing behind.
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [$base]])->assertStatus(422)->assertJsonPath('error.code', 'expiry_required');
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [$base + ['expiry_date' => now()->subDay()->format('Y-m-d')]]])->assertStatus(422);
        $this->assertSame(0, DB::table('goods_received_notes')->count());
        $this->assertSame(0, DB::table('inventory_batches')->count());

        $ok = $base + ['expiry_date' => now()->addMonths(6)->format('Y-m-d')];
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [$ok]])->assertCreated();
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [['expiry_date' => now()->addYear()->format('Y-m-d')] + $ok]])
            ->assertStatus(422)->assertJsonPath('error.code', 'batch_expiry_mismatch');

        $f2 = $this->makeFacility($this->org, 'F2');
        $other = $this->as($this->admin)->postJson('/api/v1/stock-locations', ['facility_id' => $f2->id, 'name' => 'Other store'])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $other, 'lines' => [$ok + ['batch_number' => 'L9']]])->assertStatus(422)->assertJsonPath('error.code', 'wrong_facility');
    }

    public function test_orders_cannot_use_inactive_suppliers_or_other_tenants_records(): void
    {
        $b = $this->makeOrg('Org B', 'professional');
        $fb = $this->makeFacility($b, 'FB');
        $managerB = $this->member($b, 'Inventory Manager', [$fb->id]);
        $foreignItem = $this->actingAsMember($managerB, $b)->postJson('/api/v1/inventory-items', ['code' => 'B-ITEM', 'name' => 'B item', 'unit' => 'box'])->json('data.id');

        $this->as($this->manager)->patchJson("/api/v1/suppliers/{$this->supplierId}", ['is_active' => false])->assertOk();
        $this->newPo()->assertStatus(422);
        $this->as($this->manager)->patchJson("/api/v1/suppliers/{$this->supplierId}", ['is_active' => true])->assertOk();
        $this->newPo([['item_id' => $foreignItem, 'quantity' => 5, 'unit_cost_minor' => 100]])->assertStatus(422);

        $this->assertSame([], $this->actingAsMember($managerB, $b)->getJson('/api/v1/suppliers')->json('data'));
        $this->actingAsMember($managerB, $b)->getJson('/api/v1/purchase-orders')->assertOk()->assertJsonCount(0, 'data');
    }

    // ------------------------------------------------------------ the ledger

    public function test_every_stock_change_is_a_ledger_row_and_balances_reconcile(): void
    {
        $batch = $this->stock($this->itemId, 100);
        $this->as($this->manager)->postJson('/api/v1/stock-adjustments', ['location_id' => $this->storeId, 'item_id' => $this->itemId, 'batch_id' => $batch->id,
            'quantity_delta' => -3, 'reason_code' => 'damage', 'note' => 'Box crushed in transit'])->assertCreated();
        $this->as($this->manager)->postJson('/api/v1/stock-adjustments', ['location_id' => $this->storeId, 'item_id' => $this->itemId, 'batch_id' => $batch->id,
            'quantity_delta' => 2, 'reason_code' => 'found', 'note' => 'Found behind shelf'])->assertCreated();

        $this->assertSame(99.0, $this->balance($batch->id));
        $moves = DB::table('stock_movements')->orderBy('id')->pluck('quantity_delta')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([100.0, -3.0, 2.0], $moves);
        $this->assertTrue($this->as($this->manager)->getJson('/api/v1/inventory/reconcile')->json('data.consistent'));
        $this->assertCount(3, $this->as($this->manager)->getJson("/api/v1/stock-movements?item_id={$this->itemId}")->json('data'));
        $this->assertSame(99.0, (float) $this->as($this->manager)->getJson("/api/v1/stock?item_id={$this->itemId}")->json('data.0.quantity'));
    }

    public function test_adjustments_need_a_reason_and_permission_and_cannot_create_negative_stock(): void
    {
        $batch = $this->stock($this->itemId, 5);
        $base = ['location_id' => $this->storeId, 'item_id' => $this->itemId, 'batch_id' => $batch->id, 'reason_code' => 'loss'];

        $this->as($this->manager)->postJson('/api/v1/stock-adjustments', $base + ['quantity_delta' => -1, 'note' => 'x'])->assertStatus(422);
        $this->as($this->manager)->postJson('/api/v1/stock-adjustments', $base + ['quantity_delta' => 0, 'note' => 'No change at all'])->assertStatus(422);
        $this->as($this->manager)->postJson('/api/v1/stock-adjustments', $base + ['quantity_delta' => -6, 'note' => 'More than we have'])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
        $this->assertSame(5.0, $this->balance($batch->id));
        $this->assertSame(1, DB::table('stock_movements')->count(), 'A refused adjustment leaves no ledger row.');
        $this->as($this->member($this->org, 'Cashier', [$this->f1->id]))->postJson('/api/v1/stock-adjustments', $base + ['quantity_delta' => -1, 'note' => 'Not allowed'])->assertForbidden();
    }

    public function test_the_database_protects_the_ledger_and_forbids_negative_balances(): void
    {
        $batch = $this->stock($this->itemId, 5);

        foreach ([
            fn () => DB::table('stock_movements')->update(['quantity_delta' => 999]),
            fn () => DB::table('stock_movements')->delete(),
            fn () => DB::table('stock_balances')->where('batch_id', $batch->id)->update(['quantity' => -1]),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database allowed an illegal stock change.');
            } catch (QueryException $e) {
                $this->assertMatchesRegularExpression('/append-only|cannot be negative/', $e->getMessage());
            }
        }

        // The conditional UPDATE is the atomic guard: only one of two "take the last 5" attempts can succeed.
        $take = fn () => DB::table('stock_balances')->where('batch_id', $batch->id)->where('quantity', '>=', 5)->update(['quantity' => DB::raw('quantity - 5')]);
        $this->assertSame(1, $take());
        $this->assertSame(0, $take());
    }

    public function test_reconcile_detects_a_balance_that_was_tampered_with(): void
    {
        $batch = $this->stock($this->itemId, 20);
        DB::table('stock_balances')->where('batch_id', $batch->id)->update(['quantity' => 50]);   // bypasses the ledger

        $res = $this->as($this->manager)->getJson('/api/v1/inventory/reconcile')->assertOk();
        $res->assertJsonPath('data.consistent', false);
        $this->assertSame(['ledger' => '20.000', 'balance' => '50.000'], collect($res->json('data.discrepancies.0'))->only(['ledger', 'balance'])->all());
    }

    // ------------------------------------------------------------ transfers, expiry, reorder

    public function test_transfers_move_stock_first_expiry_first_out_between_locations(): void
    {
        $soon = $this->stock($this->itemId, 10, '+2 months', 'SOON');
        $late = $this->stock($this->itemId, 10, '+1 year', 'LATE');
        $ward = $this->as($this->manager)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Ward 1', 'type' => 'ward'])->json('data.id');

        $moved = $this->as($this->manager)->postJson('/api/v1/stock-transfers', ['item_id' => $this->itemId, 'from_location_id' => $this->storeId, 'to_location_id' => $ward, 'quantity' => 12])
            ->assertCreated()->json('data');
        $this->assertSame([['SOON', '10.000'], ['LATE', '2.000']], array_map(fn ($m) => [$m['batch_number'], $m['quantity']], $moved));
        $this->assertSame(0.0, $this->balance($soon->id));
        $this->assertSame(8.0, $this->balance($late->id));
        $this->assertSame(10.0, $this->balance($soon->id, $ward));
        $this->assertTrue($this->as($this->manager)->getJson('/api/v1/inventory/reconcile')->json('data.consistent'));

        $this->as($this->manager)->postJson('/api/v1/stock-transfers', ['item_id' => $this->itemId, 'from_location_id' => $this->storeId, 'to_location_id' => $this->storeId, 'quantity' => 1])->assertStatus(422);
        $this->as($this->manager)->postJson('/api/v1/stock-transfers', ['item_id' => $this->itemId, 'from_location_id' => $this->storeId, 'to_location_id' => $ward, 'quantity' => 99])->assertStatus(409);
        $this->assertSame(8.0, $this->balance($late->id), 'A refused transfer must not move anything.');
    }

    public function test_expiring_stock_is_reported_and_expired_stock_can_be_written_off(): void
    {
        $this->stock($this->itemId, 4, '+20 days', 'NEAR');
        $dead = $this->stock($this->itemId, 6, '+1 year', 'DEAD');
        $this->stock($this->itemId, 9, '+2 years', 'FAR');
        DB::table('inventory_batches')->where('id', $dead->id)->update(['expiry_date' => now()->subDays(3)->format('Y-m-d')]);   // it expired on the shelf

        $rows = collect($this->as($this->manager)->getJson('/api/v1/inventory/expiring?days=30')->assertOk()->json('data'))->keyBy('batch_number');
        $this->assertSame(['DEAD', 'NEAR'], $rows->keys()->sort()->values()->all());
        $this->assertTrue($rows['DEAD']['expired']);
        $this->assertFalse($rows['NEAR']['expired']);

        $stockList = collect($this->as($this->manager)->getJson('/api/v1/stock')->json('data'))->pluck('batch_number')->all();
        $this->assertNotContains('DEAD', $stockList, 'Expired stock is not listed as available.');

        $this->as($this->member($this->org, 'Pharmacist', [$this->f1->id]))->postJson('/api/v1/stock/write-off-expired', ['location_id' => $this->storeId])->assertOk()->assertJsonPath('data.batches_written_off', 1);
        $this->assertSame(0.0, $this->balance($dead->id));
        $this->assertSame('expiry_writeoff', DB::table('stock_movements')->orderByDesc('id')->value('reason'));
        $this->as($this->manager)->postJson('/api/v1/stock/write-off-expired', ['location_id' => $this->storeId])->assertOk()->assertJsonPath('data.batches_written_off', 0);
    }

    public function test_reorder_alerts_account_for_stock_on_hand_and_on_order(): void
    {
        $batch = $this->stock($this->itemId, 4);   // reorder level is 10
        $alert = $this->as($this->manager)->getJson("/api/v1/inventory/reorder-alerts?facility_id={$this->f1->id}")->assertOk()->json('data');
        $this->assertSame('GLV-M', $alert[0]['code']);
        $this->assertSame('4.000', $alert[0]['on_hand']);
        $this->assertSame('0.000', $alert[0]['on_order']);

        $poId = $this->newPo()->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertOk();
        $this->assertSame('100.000', $this->as($this->manager)->getJson("/api/v1/inventory/reorder-alerts?facility_id={$this->f1->id}")->json('data.0.on_order'));

        $this->stock($this->itemId, 20, '+1 year', 'B2');
        $this->assertSame([], $this->as($this->manager)->getJson("/api/v1/inventory/reorder-alerts?facility_id={$this->f1->id}")->json('data'));
    }

    // ------------------------------------------------------------ scope and isolation

    public function test_stock_is_scoped_to_the_callers_facilities_and_organization(): void
    {
        $this->stock($this->itemId, 10);
        $f2 = $this->makeFacility($this->org, 'F2');
        $managerF2 = $this->member($this->org, 'Inventory Manager', [$f2->id]);
        $b = $this->makeOrg('Org B', 'professional');
        $managerB = $this->member($b, 'Inventory Manager', [$this->makeFacility($b, 'FB')->id]);

        $this->assertSame([], $this->as($managerF2)->getJson('/api/v1/stock')->json('data'));
        $this->assertSame([], $this->as($managerF2)->getJson('/api/v1/stock-locations')->json('data'));
        $this->as($managerF2)->postJson('/api/v1/stock-adjustments', ['location_id' => $this->storeId, 'item_id' => $this->itemId,
            'batch_id' => InventoryBatch::query()->withoutGlobalScopes()->value('id'), 'quantity_delta' => -1, 'reason_code' => 'loss', 'note' => 'Reaching across facilities'])->assertNotFound();
        $this->as($managerF2)->postJson('/api/v1/stock-transfers', ['item_id' => $this->itemId, 'from_location_id' => $this->storeId, 'to_location_id' => $this->storeId, 'quantity' => 1])->assertNotFound();
        $this->assertSame([], $this->actingAsMember($managerB, $b)->getJson('/api/v1/stock')->json('data'));
        $this->assertSame([], $this->actingAsMember($managerB, $b)->getJson('/api/v1/inventory-items')->json('data'));
    }

    public function test_the_database_rejects_stock_in_another_tenants_location(): void
    {
        $batch = $this->stock($this->itemId, 1);
        $b = $this->makeOrg('Org B', 'professional');
        $foreignLocation = $this->actingAsMember($this->member($b, 'Inventory Manager', [$this->makeFacility($b, 'FB')->id]), $b)
            ->postJson('/api/v1/stock-locations', ['facility_id' => DB::table('facilities')->where('organization_id', $b->id)->value('id'), 'name' => 'B store'])->json('data.id');

        $this->expectException(QueryException::class);
        DB::table('stock_balances')->insert(['id' => (string) Str::ulid(), 'organization_id' => $this->org->id, 'item_id' => $this->itemId, 'batch_id' => $batch->id,
            'location_id' => $foreignLocation, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_stock_changes_by_adjustment_are_audited_and_the_goods_note_is_immutable(): void
    {
        $poId = $this->newPo()->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertOk();
        $item = DB::table('purchase_order_items')->where('purchase_order_id', $poId)->value('id');
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [
            ['po_item_id' => $item, 'quantity' => 5, 'batch_number' => 'L1', 'expiry_date' => now()->addYear()->format('Y-m-d')]]])->assertCreated();

        $this->assertTrue(AuditLog::query()->where('action', 'like', '%PurchaseOrder.updated')->exists(), 'Order status changes are audited.');
        try {
            DB::table('goods_received_notes')->update(['notes' => 'edited']);
            $this->fail('A goods-received note must be immutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ review findings

    public function test_a_purchase_request_can_only_be_ordered_for_its_own_facility(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');
        $mgrF2 = $this->member($this->org, 'Inventory Manager', [$f2->id]);
        $supplier = $this->as($mgrF2)->postJson('/api/v1/suppliers', ['name' => 'Second supplier'])->json('data.id');
        $req = $this->as($this->manager)->postJson('/api/v1/purchase-requests', ['facility_id' => $this->f1->id, 'items' => [['item_id' => $this->itemId, 'quantity' => 5]]])->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-requests/{$req}/decision", ['decision' => 'approve'])->assertOk();

        // A manager at facility F2 tries to consume F1's approved request.
        $this->as($mgrF2)->postJson('/api/v1/purchase-orders', ['facility_id' => $f2->id, 'supplier_id' => $supplier, 'request_id' => $req,
            'items' => [['item_id' => $this->itemId, 'quantity' => 5, 'unit_cost_minor' => 100]]])->assertStatus(422)->assertJsonPath('error.code', 'request_facility_mismatch');
        $this->assertSame('approved', DB::table('purchase_requests')->where('id', $req)->value('status'));
    }

    public function test_goods_are_valued_at_the_order_price_not_the_receivers_claim(): void
    {
        $poId = $this->newPo()->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertOk();
        $item = DB::table('purchase_order_items')->where('purchase_order_id', $poId)->value('id');

        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [[
            'po_item_id' => $item, 'quantity' => 10, 'batch_number' => 'L1', 'expiry_date' => now()->addYear()->format('Y-m-d'), 'unit_cost_minor' => 1]]])->assertCreated();

        $this->assertSame(25000, (int) DB::table('inventory_batches')->where('batch_number', 'L1')->value('unit_cost_minor'));
        $this->assertSame(25000, (int) DB::table('goods_received_items')->value('unit_cost_minor'));
    }

    public function test_microscopic_and_exponent_quantities_cannot_break_or_zero_an_order(): void
    {
        foreach ([0.0004, 0.00001, '1e-5'] as $qty) {
            $this->as($this->manager)->postJson('/api/v1/purchase-orders', ['facility_id' => $this->f1->id, 'supplier_id' => $this->supplierId,
                'items' => [['item_id' => $this->itemId, 'quantity' => $qty, 'unit_cost_minor' => 100]]])->assertStatus(422);
            $this->as($this->manager)->postJson('/api/v1/purchase-requests', ['facility_id' => $this->f1->id, 'items' => [['item_id' => $this->itemId, 'quantity' => $qty]]])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('purchase_order_items')->count());
        $this->assertSame(0, DB::table('purchase_request_items')->count());
    }

    public function test_reconcile_only_reports_the_callers_facilities(): void
    {
        $batch = $this->stock($this->itemId, 10);
        DB::table('stock_balances')->where('batch_id', $batch->id)->update(['quantity' => 99]);   // a discrepancy at F1
        $f2 = $this->makeFacility($this->org, 'F2');
        $mgrF2 = $this->member($this->org, 'Inventory Manager', [$f2->id]);

        $this->as($this->manager)->getJson('/api/v1/inventory/reconcile')->assertJsonPath('data.consistent', false);
        $this->as($mgrF2)->getJson('/api/v1/inventory/reconcile')->assertJsonPath('data.consistent', true)->assertJsonCount(0, 'data.discrepancies');
    }

    public function test_goods_cannot_be_received_into_a_retired_location(): void
    {
        $poId = $this->newPo()->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertOk();
        $item = DB::table('purchase_order_items')->where('purchase_order_id', $poId)->value('id');
        DB::table('stock_locations')->where('id', $this->storeId)->update(['is_active' => false]);

        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/receipts", ['location_id' => $this->storeId, 'lines' => [[
            'po_item_id' => $item, 'quantity' => 5, 'batch_number' => 'L1', 'expiry_date' => now()->addYear()->format('Y-m-d')]]])->assertStatus(422)->assertJsonPath('error.code', 'location_inactive');
    }

    public function test_a_cancelled_order_cannot_be_approved_or_received(): void
    {
        $poId = $this->newPo()->json('data.id');
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertStatus(409);
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$poId}/cancel")->assertStatus(409);
    }

    // ------------------------------------------------------------ what the stock pages read

    public function test_the_overview_shows_what_a_facility_has_what_is_low_and_what_is_coming(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');
        $elsewhere = $this->as($this->admin)->postJson('/api/v1/stock-locations', ['facility_id' => $f2->id, 'name' => 'Other store'])->json('data.id');
        $ward = $this->as($this->manager)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Ward shelf', 'type' => 'ward'])->json('data.id');
        $tape = $this->as($this->manager)->postJson('/api/v1/inventory-items', ['code' => 'TAPE', 'name' => 'Tape', 'unit' => 'roll'])->json('data.id');
        $this->stock($this->itemId, 6, '+30 days', 'SOON');
        $this->stock($this->itemId, 3, '+1 year', 'LATER', $ward);
        $this->stock($this->itemId, 5, '+1 year', 'LATER', $elsewhere);
        $old = $this->stock($this->itemId, 2, '+2 days', 'OLD');
        DB::table('inventory_batches')->where('id', $old->id)->update(['expiry_date' => now()->subDay()->format('Y-m-d')]);
        $po = $this->newPo([['item_id' => $this->itemId, 'quantity' => 20, 'unit_cost_minor' => 100]])->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$po}/approve")->assertOk();

        $look = fn (string $more = '', $who = null) => $this->as($who ?? $this->manager)->getJson("/api/v1/inventory/overview?facility_id={$this->f1->id}{$more}")->assertOk()->json();
        $all = $look();
        $gloves = $all['data'][0];
        $this->assertSame(['GLV-M', '9.000', '2.000', '20.000', true, now()->addDays(30)->format('Y-m-d'), true],
            [$gloves['code'], $gloves['on_hand'], $gloves['expired'], $gloves['on_order'], $gloves['low'], $gloves['next_expiry'], $gloves['expires_soon']]);
        $this->assertSame([['Main store', '6.000', '2.000'], ['Ward shelf', '3.000', '0.000']], array_map(fn ($p) => [$p['name'], $p['on_hand'], $p['expired']], $gloves['places']));
        $this->assertSame(['Tape', '0.000', false, null, []], [$all['data'][1]['name'], $all['data'][1]['on_hand'], $all['data'][1]['low'], $all['data'][1]['next_expiry'], $all['data'][1]['places']], 'No order level, so it is never low.');
        $this->assertSame(['items' => 2, 'low' => 1, 'unused' => 0, 'more' => false, 'soon_days' => 90], $all['meta']);
        $this->assertSame(['GLV-M'], array_column($look('&show=low')['data'], 'code'));
        $this->assertSame(['TAPE'], array_column($look('&q=tap')['data'], 'code'));

        // Out of use: gone from the list, unless some of it is still there.
        $this->as($this->manager)->patchJson("/api/v1/inventory-items/{$tape}", ['is_active' => false])->assertOk();
        $this->as($this->manager)->patchJson("/api/v1/inventory-items/{$this->itemId}", ['is_active' => false])->assertOk();
        $this->assertSame(['GLV-M'], array_column($look()['data'], 'code'));
        $this->assertSame(['GLV-M', 'TAPE'], array_column($look('&show=unused')['data'], 'code'));

        $this->as($this->manager)->getJson("/api/v1/inventory/overview?facility_id={$f2->id}")->assertNotFound();
        $this->as($this->member($this->org, 'Cashier', [$this->f1->id]))->getJson("/api/v1/inventory/overview?facility_id={$this->f1->id}")->assertForbidden();
    }

    public function test_one_item_shows_its_batches_and_its_history_with_names(): void
    {
        $this->stock($this->itemId, 6, '+30 days', 'SOON');
        $later = $this->stock($this->itemId, 4, '+1 year', 'LATER');
        $this->as($this->manager)->postJson('/api/v1/stock-adjustments', ['location_id' => $this->storeId, 'item_id' => $this->itemId, 'batch_id' => $later->id, 'quantity_delta' => -1, 'reason_code' => 'damage', 'note' => 'Torn box'])->assertCreated();

        $item = $this->as($this->approver)->getJson("/api/v1/inventory-items/{$this->itemId}")->assertOk()->json('data');
        $this->assertSame(['9.000', '0.000', '0.000', true, true], [$item['on_hand'], $item['expired'], $item['on_order'], $item['low'], $item['expires_soon']]);
        $this->as($this->approver)->getJson("/api/v1/inventory-items/{$this->itemId}?facility_id={$this->f1->id}")->assertOk()->assertJsonPath('data.on_hand', '9.000');
        $this->as($this->approver)->getJson("/api/v1/inventory-items/{$this->itemId}?facility_id={$this->makeFacility($this->org, 'F3')->id}")->assertNotFound();
        $this->assertSame([['SOON', '6.000', 'Main store', false], ['LATER', '3.000', 'Main store', false]], array_map(fn ($s) => [$s['batch_number'], $s['quantity'], $s['location'], $s['expired']], $item['stock']));
        $last = $item['movements'][0];
        $this->assertSame(['adjustment', '-1.000', 'Torn box', $this->manager->name, 'Main store', 'LATER'], [$last['reason'], number_format((float) $last['quantity_delta'], 3, '.', ''), $last['note'], $last['actor_name'], $last['location'], $last['batch_number']]);
        $this->assertSame('Examination gloves (M)', $this->as($this->manager)->getJson('/api/v1/stock-movements')->json('data.0.item_name'));

        // Someone at another place of the same hospital sees the item, but not what is here.
        $far = $this->member($this->org, 'Inventory Manager', [$this->makeFacility($this->org, 'F2')->id]);
        $this->as($far)->getJson("/api/v1/inventory-items/{$this->itemId}")->assertOk()->assertJsonPath('data.stock', [])->assertJsonPath('data.movements', []);
        $b = $this->makeOrg('Other Org', 'professional');
        $this->as($this->member($b, 'Inventory Manager'), $b)->getJson("/api/v1/inventory-items/{$this->itemId}")->assertNotFound();
    }

    public function test_stock_that_is_already_there_can_be_entered_with_its_batch(): void
    {
        $enter = fn (array $more, $who = null) => $this->as($who ?? $this->manager)->postJson('/api/v1/stock-adjustments', $more + ['location_id' => $this->storeId, 'item_id' => $this->itemId,
            'batch_number' => 'SHELF-1', 'expiry_date' => now()->addYear()->format('Y-m-d'), 'quantity_delta' => 40, 'reason_code' => 'opening', 'note' => 'First count of the store']);
        $enter([])->assertCreated();
        $enter(['quantity_delta' => 2, 'reason_code' => 'found', 'note' => 'Behind the door'])->assertCreated();
        $this->assertSame(1, DB::table('inventory_batches')->count());
        $this->assertSame(42.0, $this->balance(DB::table('inventory_batches')->value('id')));
        $this->assertSame([], $this->inTenant($this->org, fn () => app(InventoryService::class)->reconcile()));

        $enter(['expiry_date' => now()->addMonth()->format('Y-m-d')])->assertStatus(422)->assertJsonPath('error.code', 'batch_expiry_mismatch');
        $enter(['batch_number' => 'OLD', 'expiry_date' => now()->subDay()->format('Y-m-d')])->assertStatus(422)->assertJsonPath('error.code', 'expiry_required');
        $enter(['batch_number' => 'NODATE', 'expiry_date' => null])->assertStatus(422)->assertJsonPath('error.code', 'expiry_required');
        $enter(['quantity_delta' => -5])->assertStatus(422);
        $enter(['batch_id' => DB::table('inventory_batches')->value('id')])->assertStatus(422);
        $enter([], $this->approver)->assertForbidden();
        $this->assertSame(1, DB::table('inventory_batches')->count(), 'A refused entry leaves no batch behind.');
    }

    public function test_requests_and_orders_carry_names_and_what_the_reader_may_do(): void
    {
        $id = $this->as($this->manager)->postJson('/api/v1/purchase-requests', ['facility_id' => $this->f1->id, 'items' => [['item_id' => $this->itemId, 'quantity' => 30]]])->assertCreated()->json('data.id');
        $mine = $this->as($this->manager)->getJson("/api/v1/purchase-requests/{$id}")->assertOk()->json('data');
        $this->assertSame(['0.000', '10.000'], [$mine['items'][0]['on_hand'], $mine['items'][0]['reorder_level']], 'What is left, for whoever decides.');
        $this->assertSame([$this->manager->name, 'Examination gloves (M)', 'box', true, false, false], [$mine['requested_by_name'], $mine['items'][0]['name'], $mine['items'][0]['unit'], $mine['mine'], $mine['allowed']['decide'], $mine['allowed']['order']]);
        $this->as($this->approver)->getJson('/api/v1/purchase-requests')->assertJsonPath('data.0.allowed.decide', true);
        $this->as($this->approver)->postJson("/api/v1/purchase-requests/{$id}/decision", ['decision' => 'approve'])->assertOk();
        $this->as($this->manager)->getJson("/api/v1/purchase-requests/{$id}")->assertJsonPath('data.allowed.order', true)->assertJsonPath('data.decided_by_name', $this->approver->name);

        $order = fn () => $this->as($this->manager)->postJson('/api/v1/purchase-orders', ['facility_id' => $this->f1->id, 'supplier_id' => $this->supplierId, 'request_id' => $id, 'items' => [['item_id' => $this->itemId, 'quantity' => 30, 'unit_cost_minor' => 1000]]]);
        $po = $order()->assertCreated()->json('data.id');
        $this->as($this->manager)->getJson("/api/v1/purchase-requests/{$id}")->assertJsonPath('data.order.id', $po)->assertJsonPath('data.allowed.order', false);
        $this->as($this->manager)->getJson("/api/v1/purchase-orders/{$po}")->assertOk()->assertJsonPath('data.supplier_name', 'MedSupply Ltd')->assertJsonPath('data.allowed', ['approve' => false, 'cancel' => true, 'receive' => false]);

        // Called off: what was asked for is still needed, and can be ordered from somebody else.
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$po}/cancel")->assertOk();
        $this->as($this->manager)->getJson("/api/v1/purchase-requests/{$id}")->assertJsonPath('data.status', 'approved')->assertJsonPath('data.order', null);
        $po = $order()->assertCreated()->json('data.id');
        $this->as($this->approver)->postJson("/api/v1/purchase-orders/{$po}/approve")->assertOk();
        $line = $this->as($this->manager)->getJson("/api/v1/purchase-orders/{$po}")->assertJsonPath('data.allowed.receive', true)->json('data.items.0.id');
        $this->as($this->manager)->postJson("/api/v1/purchase-orders/{$po}/receipts", ['location_id' => $this->storeId, 'lines' => [['po_item_id' => $line, 'quantity' => 10, 'batch_number' => 'N1', 'expiry_date' => now()->addYear()->format('Y-m-d')]]])->assertCreated();
        $got = $this->as($this->approver)->getJson("/api/v1/purchase-orders/{$po}")->assertOk()->json('data');
        $this->assertSame(['partially_received', $this->manager->name, 'Main store', 'N1', false], [$got['status'], $got['receipts'][0]['received_by_name'], $got['receipts'][0]['location_name'], $got['receipts'][0]['items'][0]['batch_number'], $got['allowed']['receive']]);

        $far = $this->member($this->org, 'Inventory Manager', [$this->makeFacility($this->org, 'F2')->id]);
        $this->as($far)->getJson("/api/v1/purchase-orders/{$po}")->assertNotFound();
        $this->as($far)->getJson("/api/v1/purchase-requests/{$id}")->assertNotFound();
    }
}
