<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\PurchaseOrderItem;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Inventory\Services\ProcurementService;
use Illuminate\Support\Facades\DB;

/**
 * The stores of the demo hospital: gloves, syringes and the like in a central store and a ward cupboard, two invented suppliers, and purchases at every step.
 *
 * Like the rest of the demo it adds only what is missing, through the services the stock pages use, in the names of the people who would do it.
 */
class DemoStock
{
    /** Code => [name, kind, counted in, order again at, has an expiry date, [[in stock at the start, days until it expires]]]. */
    private const ITEMS = [
        'DEMO-GLOVE' => ['DEMO Examination gloves, medium', 'consumable', 'box', 20, true, [[60, 700]]],
        'DEMO-SYR5' => ['DEMO Syringe 5 mL', 'consumable', 'piece', 200, true, [[60, 500]]],
        'DEMO-CANN20' => ['DEMO Cannula size 20', 'consumable', 'piece', 50, true, [[30, 400]]],
        'DEMO-GAUZE' => ['DEMO Gauze swabs, sterile', 'consumable', 'pack', 30, true, [[25, 40], [65, 600]]],
        'DEMO-MASK' => ['DEMO Face masks', 'consumable', 'box', 10, true, [[4, 2], [40, 800]]],
        'DEMO-SUTURE' => ['DEMO Suture 3-0', 'consumable', 'box', 5, true, []],
        'DEMO-TAPE' => ['DEMO Surgical tape', 'consumable', 'roll', 10, false, [[24, null]]],
        'DEMO-THERM' => ['DEMO Digital thermometer', 'equipment', 'piece', 0, false, []],
    ];

    /** These always have a batch that runs out soon, so that there is something to use first: code => [how many, days]. */
    private const SOON = ['DEMO-GAUZE' => [25, 40], 'DEMO-MASK' => [4, 2]];

    private Facility $facility;

    /** @var array<string, User> */
    private array $staff;

    /** @var array<string, InventoryItem> by code */
    private array $items = [];

    private StockLocation $store;

    public function __construct(private readonly InventoryService $stock, private readonly ProcurementService $buying) {}

    /**
     * @param  array<string, User>  $staff
     * @param  callable(string, callable): void  $part
     */
    public function load(Facility $facility, array $staff, callable $part): void
    {
        [$this->facility, $this->staff] = [$facility, $staff];
        $part('Stock', $this->shelves(...));
        $part('Orders to suppliers', $this->purchases(...));
    }

    private function as(string $role, callable $step): mixed
    {
        $before = auth()->user();
        auth()->setUser($this->staff[$role]);
        try {
            return $step($this->staff[$role]);
        } finally {
            $before ? auth()->setUser($before) : auth()->forgetUser();
        }
    }

    private function shelves(): void
    {
        $this->as('Inventory Manager', function (User $by) {
            $place = fn (string $name, string $type) => StockLocation::query()->firstOrCreate(['facility_id' => $this->facility->id, 'name' => $name], ['type' => $type])->refresh();       // so that it knows it is in use
            $this->store = $place('DEMO Central Store', 'store');
            $cupboard = $place('DEMO Ward Cupboard', 'ward');

            foreach (self::ITEMS as $code => [$name, $type, $unit, $level, $expires, $batches]) {
                $item = $this->items[$code] = InventoryItem::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'unit' => $unit, 'reorder_level' => $level, 'track_expiry' => $expires]);
                if ($item->wasRecentlyCreated) {
                    foreach ($batches as [$many, $days]) {
                        $this->put($item, $many, $days, 'opening', 'In stock when the book was started', $by);
                    }
                }
            }
            if ($this->items['DEMO-GLOVE']->wasRecentlyCreated) {
                $this->stock->transfer($this->items['DEMO-GLOVE'], $this->store, $cupboard, '8', $by, 'For the wards (demo)');
                $this->stock->transfer($this->items['DEMO-SYR5'], $this->store, $cupboard, '20', $by, 'For the wards (demo)');
                $tape = $this->items['DEMO-TAPE'];
                $this->stock->adjust($tape, $this->store, $this->stock->defaultBatch($tape), '-2', 'damage', 'Two rolls got wet (invented)', $by);
            }
            foreach (self::SOON as $code => [$many, $days]) {
                $there = InventoryBatch::query()->where('item_id', $this->items[$code]->id)->where('expiry_date', '<=', now()->addDays(90)->format('Y-m-d'))
                    ->whereIn('id', DB::table('stock_balances')->where('location_id', $this->store->id)->where('quantity', '>', 0)->select('batch_id'))->exists();
                if (! $there && $this->store->is_active) {
                    $this->put($this->items[$code], $many, $days, 'found', 'Found at the back of the shelf (invented)', $by);
                }
            }
        });
    }

    private function put(InventoryItem $item, int $many, ?int $days, string $why, string $note, User $by): void
    {
        $expiry = $days === null ? null : now()->addDays($days);
        $this->stock->enter($item, $this->store, $expiry ? $item->code.'-'.$expiry->format('ymd') : 'DEFAULT', $expiry?->format('Y-m-d'), (string) $many, $why, $note, $by);
    }

    /** One purchase at every step: waiting for a decision, approved and not ordered yet, an order to approve, one that is half delivered and one that is finished. */
    private function purchases(): void
    {
        $supplier = fn (string $name, string $phone, string $contact) => Supplier::query()->firstOrCreate(['name' => $name], ['contact_name' => $contact, 'phone' => $phone, 'email' => 'orders@salora-demo.example.test', 'address' => '2 Demo Avenue, Ikeja (invented address)']);
        $medical = $supplier('DEMO Medical Supplies', '08030000006', 'Demo Seller');
        $pharma = $supplier('DEMO Pharma Distributors', '08030000007', 'Demo Representative');

        $has = fn (string $model, array $statuses) => $model::query()->where('facility_id', $this->facility->id)->whereIn('status', $statuses)->exists();
        if (! $has(PurchaseOrder::class, ['received'])) {
            $order = $this->order($medical, null, 'DEMO-THERM', 12, 450000, 0);
            $this->approve($order);
            $this->receive($order, 12, null, null);
        }
        if (! $has(PurchaseOrder::class, ['approved', 'partially_received'])) {
            $request = $this->ask('DEMO-SYR5', 500, 'The wards use about 40 a day (invented).');
            $this->decide($request);
            $order = $this->order($medical, $request, 'DEMO-SYR5', 500, 4500, 4);
            $this->approve($order);
            $this->receive($order, 100, 'First box of five. The rest comes on the next van (invented).', 540);
        }
        if (! $has(PurchaseOrder::class, ['draft'])) {
            $this->order($pharma, null, 'DEMO-GAUZE', 100, 85000, 7);
        }
        if (! $has(PurchaseRequest::class, ['approved'])) {
            $this->decide($this->ask('DEMO-SUTURE', 20, 'None left since the last theatre day (invented).'));
        }
        if (! $has(PurchaseRequest::class, ['submitted'])) {
            $this->ask('DEMO-CANN20', 200, 'Enough for about three days on the wards (invented).');
        }
    }

    private function ask(string $code, int $many, string $why): PurchaseRequest
    {
        return $this->as('Inventory Manager', fn (User $by) => $this->buying->createRequest($this->facility->id, [['item_id' => $this->items[$code]->id, 'quantity' => $many]], $why, $by));
    }

    private function decide(PurchaseRequest $request): void
    {
        $this->as('Hospital Administrator', fn (User $by) => $this->buying->decideRequest($request, 'approve', null, $by));
    }

    private function order(Supplier $supplier, ?PurchaseRequest $request, string $code, int $many, int $price, int $days): PurchaseOrder
    {
        return $this->as('Inventory Manager', fn (User $by) => $this->buying->createOrder(['facility_id' => $this->facility->id, 'supplier_id' => $supplier->id, 'request_id' => $request?->id,
            'expected_date' => $days ? now()->addDays($days)->format('Y-m-d') : null], [['item_id' => $this->items[$code]->id, 'quantity' => $many, 'unit_cost_minor' => $price]], $by));
    }

    private function approve(PurchaseOrder $order): void
    {
        $this->as('Hospital Administrator', fn (User $by) => $this->buying->approveOrder($order, $by));
    }

    private function receive(PurchaseOrder $order, int $many, ?string $note, ?int $days): void
    {
        $line = PurchaseOrderItem::query()->where('purchase_order_id', $order->id)->firstOrFail();
        $expiry = $days === null ? null : now()->addDays($days);
        $this->as('Inventory Manager', fn (User $by) => $this->buying->receive($order, $this->store, [['po_item_id' => $line->id, 'quantity' => $many,
            'batch_number' => $expiry ? 'DEMO-'.$expiry->format('ymd') : 'DEFAULT', 'expiry_date' => $expiry?->format('Y-m-d')]], $note, $by));
    }
}
