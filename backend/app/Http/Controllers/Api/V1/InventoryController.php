<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryCategory;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Inventory\Services\StockBook;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly InventoryService $inventory, private readonly StockBook $book) {}

    // ---------------------------------------------------------------- catalogue

    public function categories(): JsonResponse
    {
        Gate::authorize('inventory.view');

        return response()->json(['data' => InventoryCategory::query()->orderBy('name')->get()]);
    }

    public function createCategory(Request $request): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $name = $request->validate(['name' => ['required', 'string', 'max:255']])['name'];
        abort_if(InventoryCategory::query()->where('name', $name)->exists(), 422, 'That category already exists.');

        return response()->json(['data' => InventoryCategory::query()->create(['name' => $name])], 201);
    }

    public function items(Request $request): JsonResponse
    {
        Gate::authorize('inventory.view');
        $query = InventoryItem::query()->orderBy('name');
        if ($request->filled('q')) {
            $q = addcslashes($request->string('q'), '%_\\');
            $query->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "{$q}%"));
        }

        return response()->json(['data' => $query->limit(200)->get()]);
    }

    /** One item with its batches, where they are, and the last things that happened to it: at one facility, or wherever the caller works. */
    public function item(Request $request, string $id): JsonResponse
    {
        Gate::authorize('inventory.view');
        $facility = $request->validate(['facility_id' => ['sometimes', 'string']])['facility_id'] ?? null;
        abort_unless($facility === null || $this->tenant->membership()->canAccessFacility($facility), 404);

        return response()->json(['data' => $this->book->item(InventoryItem::query()->findOrFail($id), $facility === null ? $this->tenant->membership()->accessibleFacilityIds() : [$facility])]);
    }

    public function createItem(Request $request): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate([
            'category_id' => ['nullable', Rule::exists('inventory_categories', 'id')->where('organization_id', $this->tenant->id())],
            'code' => ['required', 'string', 'max:40', 'alpha_dash'], 'name' => ['required', 'string', 'max:255'],
            'type' => ['sometimes', Rule::in(['consumable', 'equipment', 'other'])],   // medications are created through the formulary
            'unit' => ['required', 'string', 'max:30'], 'reorder_level' => ['sometimes', 'numeric', 'min:0'], 'track_expiry' => ['sometimes', 'boolean'],
        ]);
        abort_if(InventoryItem::query()->where('code', $data['code'])->exists(), 422, 'That item code already exists.');

        return response()->json(['data' => InventoryItem::query()->create($data)], 201);
    }

    public function updateItem(Request $request, string $id): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $item = InventoryItem::query()->findOrFail($id);
        $item->update($request->validate(['name' => ['sometimes', 'string', 'max:255'], 'reorder_level' => ['sometimes', 'numeric', 'min:0'], 'is_active' => ['sometimes', 'boolean']]));

        return response()->json(['data' => $item]);
    }

    public function locations(): JsonResponse
    {
        Gate::authorize('inventory.view');
        $query = StockLocation::query()->orderBy('name');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function createLocation(Request $request): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'name' => ['required', 'string', 'max:255'], 'type' => ['sometimes', Rule::in(['store', 'pharmacy', 'ward', 'theatre', 'other'])],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        abort_if(StockLocation::query()->where('facility_id', $data['facility_id'])->where('name', $data['name'])->exists(), 422, 'That location already exists at this facility.');

        return response()->json(['data' => StockLocation::query()->create($data)], 201);
    }

    public function suppliers(): JsonResponse
    {
        Gate::authorize('inventory.view');

        return response()->json(['data' => Supplier::query()->orderBy('name')->get()]);
    }

    public function createSupplier(Request $request): JsonResponse
    {
        Gate::authorize('procurement.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'contact_name' => ['nullable', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'], 'address' => ['nullable', 'string', 'max:255']]);
        abort_if(Supplier::query()->where('name', $data['name'])->exists(), 422, 'That supplier already exists.');

        return response()->json(['data' => Supplier::query()->create($data)], 201);
    }

    public function updateSupplier(Request $request, string $id): JsonResponse
    {
        Gate::authorize('procurement.manage');
        $supplier = Supplier::query()->findOrFail($id);
        $supplier->update($request->validate(['contact_name' => ['nullable', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'], 'address' => ['nullable', 'string', 'max:255'], 'is_active' => ['sometimes', 'boolean']]));

        return response()->json(['data' => $supplier]);
    }

    // ---------------------------------------------------------------- stock views

    /** Every item with what a facility has of it, what is on the way, and whether it is running low. `show`: all, low or unused. */
    public function overview(Request $request): JsonResponse
    {
        Gate::authorize('inventory.view');
        $data = $request->validate(['facility_id' => ['required', 'string'], 'q' => ['nullable', 'string', 'max:100'], 'show' => ['sometimes', Rule::in(['all', 'low', 'unused'])]]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);

        return response()->json($this->book->overview($data['facility_id'], $data['q'] ?? null, $data['show'] ?? 'all'));
    }

    public function stock(Request $request): JsonResponse
    {
        Gate::authorize('inventory.view');
        $data = $request->validate(['location_id' => ['nullable', 'string'], 'item_id' => ['nullable', 'string'], 'include_expired' => ['sometimes', 'boolean']]);
        $query = DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
            ->join('inventory_items as i', 'i.id', '=', 'b.item_id')->where('b.organization_id', $this->tenant->requireId())->where('b.quantity', '>', 0)
            ->orderBy('i.name')->orderByRaw('ib.expiry_date is null')->orderBy('ib.expiry_date');
        $this->limitToFacilities($query, 'l.facility_id');
        foreach (['location_id' => 'b.location_id', 'item_id' => 'b.item_id'] as $param => $col) {
            if (! empty($data[$param])) {
                $query->where($col, $data[$param]);
            }
        }
        if (! $request->boolean('include_expired')) {
            $query->where(fn ($q) => $q->whereNull('ib.expiry_date')->orWhere('ib.expiry_date', '>=', now()->format('Y-m-d')));
        }

        return response()->json(['data' => $query->limit(500)->get(['b.item_id', 'i.code', 'i.name', 'i.unit', 'b.location_id', 'l.name as location', 'b.batch_id',
            'ib.batch_number', 'ib.expiry_date', 'b.quantity'])]);
    }

    public function movements(Request $request): JsonResponse
    {
        Gate::authorize('inventory.view');

        return response()->json(['data' => $this->book->movements(function ($query) use ($request) {
            foreach (['item_id', 'location_id', 'reason'] as $f) {
                if ($request->filled($f)) {
                    $query->where('m.'.$f, $request->string($f));
                }
            }
        }, $this->tenant->membership()->accessibleFacilityIds(), 200)]);
    }

    public function expiring(Request $request): JsonResponse
    {
        Gate::authorize('inventory.view');
        $days = min(max((int) $request->input('days', 90), 1), 730);
        $query = DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
            ->join('inventory_items as i', 'i.id', '=', 'b.item_id')->where('b.organization_id', $this->tenant->requireId())->where('b.quantity', '>', 0)
            ->whereNotNull('ib.expiry_date')->where('ib.expiry_date', '<=', now()->addDays($days)->format('Y-m-d'))->orderBy('ib.expiry_date');
        $this->limitToFacilities($query, 'l.facility_id');

        return response()->json(['data' => $query->get(['b.item_id', 'i.name', 'i.code', 'i.unit', 'ib.batch_number', 'ib.expiry_date', 'b.quantity', 'l.name as location', 'l.facility_id', 'b.location_id', 'b.batch_id'])
            ->map(fn ($r) => (array) $r + ['expired' => $r->expiry_date < now()->format('Y-m-d')])]);
    }

    /** Items at or below their reorder level at a facility, with what is already on order. */
    public function reorderAlerts(Request $request): JsonResponse
    {
        Gate::authorize('inventory.view');
        $facilityId = $request->validate(['facility_id' => ['required', 'string']])['facility_id'];
        abort_unless($this->tenant->membership()->canAccessFacility($facilityId), 404);

        $alerts = [];
        foreach (InventoryItem::query()->where('is_active', true)->where('reorder_level', '>', 0)->get() as $item) {
            $onHand = $this->inventory->onHand($item->id, $facilityId);
            if (bccomp($onHand, $this->inventory->fmt($item->reorder_level), 3) <= 0) {
                $onOrder = (string) DB::table('purchase_order_items as poi')->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
                    ->where('poi.organization_id', $this->tenant->requireId())->where('poi.item_id', $item->id)->where('po.facility_id', $facilityId)
                    ->whereIn('po.status', ['approved', 'partially_received'])->selectRaw('coalesce(sum(poi.quantity_ordered - poi.quantity_received), 0) as open')->value('open');
                $alerts[] = ['item_id' => $item->id, 'code' => $item->code, 'name' => $item->name, 'unit' => $item->unit, 'on_hand' => $onHand,
                    'reorder_level' => $this->inventory->fmt($item->reorder_level), 'on_order' => $this->inventory->fmt($onOrder)];
            }
        }

        return response()->json(['data' => $alerts]);
    }

    // ---------------------------------------------------------------- stock changes

    /**
     * Corrects what the book says. Either a batch it knows (`batch_id`), or one that is on the shelf but not in the book (`batch_number`, with its expiry date):
     * that is also how a hospital enters the stock it already has when it starts.
     */
    public function adjust(Request $request): JsonResponse
    {
        Gate::authorize('inventory.adjust');
        $data = $request->validate([
            'location_id' => ['required', 'string'], 'item_id' => ['required', 'string'], 'batch_id' => ['required_without:batch_number', 'prohibits:batch_number', 'string'],
            'batch_number' => ['required_without:batch_id', 'string', 'max:60'], 'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'quantity_delta' => ['required', 'numeric', 'not_in:0', 'between:-1000000,1000000', fn ($a, $v, $fail) => abs((float) $v) < 0.001 ? $fail('The adjustment is too small.') : null],
            'reason_code' => ['required', Rule::in(['count_correction', 'damage', 'expiry', 'theft', 'loss', 'found', 'opening', 'other'])],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $location = $this->location($data['location_id']);
        $item = InventoryItem::query()->findOrFail($data['item_id']);
        $adjustment = isset($data['batch_id'])
            ? $this->inventory->adjust($item, $location, InventoryBatch::query()->where('item_id', $item->id)->findOrFail($data['batch_id']), (string) $data['quantity_delta'], $data['reason_code'], $data['note'], $request->user())
            : $this->inventory->enter($item, $location, $data['batch_number'], $data['expiry_date'] ?? null, (string) $data['quantity_delta'], $data['reason_code'], $data['note'], $request->user());

        return response()->json(['data' => $adjustment], 201);
    }

    public function transfer(Request $request): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate(['item_id' => ['required', 'string'], 'from_location_id' => ['required', 'string'], 'to_location_id' => ['required', 'string'],
            'quantity' => ['required', 'numeric', 'min:0.001', 'max:1000000'], 'note' => ['nullable', 'string', 'max:500']]);
        $moved = $this->inventory->transfer(InventoryItem::query()->findOrFail($data['item_id']), $this->location($data['from_location_id']),
            $this->location($data['to_location_id']), (string) $data['quantity'], $request->user(), $data['note'] ?? null);

        return response()->json(['data' => array_map(fn ($m) => ['batch_id' => $m['batch']->id, 'batch_number' => $m['batch']->batch_number, 'quantity' => $m['quantity']], $moved)], 201);
    }

    public function writeOffExpired(Request $request): JsonResponse
    {
        Gate::authorize('inventory.adjust');
        $location = $this->location($request->validate(['location_id' => ['required', 'string']])['location_id']);

        return response()->json(['data' => ['batches_written_off' => $this->inventory->writeOffExpired($location, $request->user())]]);
    }

    public function reconcile(): JsonResponse
    {
        Gate::authorize('inventory.adjust');
        $problems = $this->inventory->reconcile($this->tenant->membership()->accessibleFacilityIds());

        return response()->json(['data' => ['consistent' => $problems === [], 'discrepancies' => $problems]]);
    }

    // ---------------------------------------------------------------- internals

    /** A location the caller may act on: it must be in use and at a facility they can access. */
    private function location(string $id): StockLocation
    {
        $location = StockLocation::query()->where('is_active', true)->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($location->facility_id), 404);

        return $location;
    }

    private function limitToFacilities($query, string $column): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn($column, $ids);
        }
    }
}
