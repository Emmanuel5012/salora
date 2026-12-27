<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\GoodsReceivedItem;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\ProcurementBook;
use App\Modules\Inventory\Services\ProcurementService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProcurementController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly ProcurementService $procurement, private readonly ProcurementBook $book) {}

    // ---------------------------------------------------------------- purchase requests

    public function requests(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['inventory.manage', 'procurement.manage', 'procurement.approve']), 403);
        $query = PurchaseRequest::query()->latest();
        $this->limit($query, 'facility_id');

        return response()->json(['data' => $this->book->requests($query->limit(100)->get(), $request->user())]);
    }

    public function showRequest(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['inventory.manage', 'procurement.manage', 'procurement.approve']), 403);
        $purchaseRequest = PurchaseRequest::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($purchaseRequest->facility_id), 404);

        return response()->json(['data' => $this->book->withStock($this->book->requests(collect([$purchaseRequest]), $request->user())[0])]);
    }

    public function createRequest(Request $request): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.item_id' => ['required', Rule::exists('inventory_items', 'id')->where('organization_id', $this->tenant->id()), 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:1000000'], 'items.*.notes' => ['nullable', 'string', 'max:500'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);

        return response()->json(['data' => $this->procurement->createRequest($data['facility_id'], $data['items'], $data['notes'] ?? null, $request->user())], 201);
    }

    public function decideRequest(Request $request, string $id): JsonResponse
    {
        Gate::authorize('procurement.approve');
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['required_if:decision,reject', 'nullable', 'string', 'max:500']]);
        $purchaseRequest = PurchaseRequest::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($purchaseRequest->facility_id), 404);

        return response()->json(['data' => $this->procurement->decideRequest($purchaseRequest, $data['decision'], $data['note'] ?? null, $request->user())]);
    }

    // ---------------------------------------------------------------- purchase orders

    public function orders(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['inventory.manage', 'procurement.manage', 'procurement.approve']), 403);
        $query = PurchaseOrder::query()->latest();
        $this->limit($query, 'facility_id');

        return response()->json(['data' => $this->book->orders($query->limit(100)->get(), $request->user())]);
    }

    /** One order with its deliveries. */
    public function showOrder(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['inventory.manage', 'procurement.manage', 'procurement.approve']), 403);
        $order = $this->order($id);

        return response()->json(['data' => $this->book->orders(collect([$order]), $request->user())[0] + ['receipts' => $this->book->receipts($order)]]);
    }

    public function createOrder(Request $request): JsonResponse
    {
        Gate::authorize('procurement.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('organization_id', $this->tenant->id())->where('is_active', true)],
            'request_id' => ['nullable', Rule::exists('purchase_requests', 'id')->where('organization_id', $this->tenant->id())],
            'expected_date' => ['nullable', 'date', 'after:today'], 'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.item_id' => ['required', Rule::exists('inventory_items', 'id')->where('organization_id', $this->tenant->id()), 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:1000000'], 'items.*.unit_cost_minor' => ['required', 'integer', 'min:0'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        $items = $data['items'];
        unset($data['items']);

        return response()->json(['data' => $this->procurement->createOrder($data, $items, $request->user())], 201);
    }

    public function approveOrder(Request $request, string $id): JsonResponse
    {
        Gate::authorize('procurement.approve');

        return response()->json(['data' => $this->procurement->approveOrder($this->order($id), $request->user())]);
    }

    public function cancelOrder(string $id): JsonResponse
    {
        abort_unless(Gate::any(['procurement.manage', 'procurement.approve']), 403);

        return response()->json(['data' => $this->procurement->cancelOrder($this->order($id))]);
    }

    public function receive(Request $request, string $id): JsonResponse
    {
        Gate::authorize('inventory.manage');
        $order = $this->order($id);
        $data = $request->validate([
            'location_id' => ['required', Rule::exists('stock_locations', 'id')->where('organization_id', $this->tenant->id())], 'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.po_item_id' => ['required', 'string'], 'lines.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:1000000'],
            'lines.*.batch_number' => ['required', 'string', 'max:60'], 'lines.*.expiry_date' => ['nullable', 'date', 'after:today']
        ]);
        $location = StockLocation::query()->findOrFail($data['location_id']);
        abort_unless($this->tenant->membership()->canAccessFacility($location->facility_id), 404);
        $grn = $this->procurement->receive($order, $location, $data['lines'], $data['notes'] ?? null, $request->user());

        return response()->json(['data' => $grn->toArray() + ['items' => GoodsReceivedItem::query()->where('grn_id', $grn->id)->get()]], 201);
    }

    public function receipts(string $id): JsonResponse
    {
        abort_unless(Gate::any(['inventory.manage', 'procurement.manage', 'procurement.approve']), 403);
        $order = $this->order($id);

        return response()->json(['data' => $this->book->receipts($order)]);
    }

    private function order(string $id): PurchaseOrder
    {
        $order = PurchaseOrder::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($order->facility_id), 404);

        return $order;
    }

    private function limit($query, string $column): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn($column, $ids);
        }
    }
}
