<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Inventory\Models\GoodsReceivedItem;
use App\Modules\Inventory\Models\GoodsReceivedNote;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\PurchaseOrderItem;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\PurchaseRequestItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Models\Supplier;
use Illuminate\Support\Collection;

/** Requests and orders as people read them: names in place of ids, and what the reader may do next. */
class ProcurementBook
{
    public function __construct(private readonly InventoryService $inventory) {}

    /** @param Collection<int, PurchaseRequest> $requests */
    public function requests(Collection $requests, User $reader): Collection
    {
        $lines = PurchaseRequestItem::query()->whereIn('request_id', $requests->pluck('id'))->get();
        $items = $this->items($lines->pluck('item_id'));
        $people = $this->people($requests->flatMap(fn ($r) => [$r->requested_by, $r->decided_by]));
        $places = $this->places($requests->pluck('facility_id'));
        $orders = PurchaseOrder::query()->whereIn('request_id', $requests->pluck('id'))->where('status', '!=', 'cancelled')->get(['id', 'request_id', 'po_number'])->keyBy('request_id');

        return $requests->map(fn (PurchaseRequest $r) => $r->toArray() + [
            'facility_name' => $places[$r->facility_id] ?? null, 'requested_by_name' => $people[$r->requested_by] ?? null, 'decided_by_name' => $people[$r->decided_by] ?? null,
            'order' => ($o = $orders->get($r->id)) ? ['id' => $o->id, 'po_number' => $o->po_number] : null, 'mine' => $r->requested_by === $reader->id,
            'allowed' => ['decide' => $r->status === 'submitted' && $r->requested_by !== $reader->id && $reader->can('procurement.approve'), 'order' => $r->status === 'approved' && $reader->can('procurement.manage')],
            'items' => $lines->where('request_id', $r->id)->map(fn ($l) => $l->toArray() + $this->named($items, $l->item_id))->values(),
        ])->values();
    }

    /** What the facility still has of each thing that was asked for: whoever decides needs to know. */
    public function withStock(array $request): array
    {
        $levels = InventoryItem::query()->whereIn('id', collect($request['items'])->pluck('item_id'))->pluck('reorder_level', 'id');

        return ['items' => collect($request['items'])->map(fn ($l) => $l + ['on_hand' => $this->inventory->onHand($l['item_id'], $request['facility_id']),
            'reorder_level' => $this->inventory->fmt($levels[$l['item_id']] ?? 0)])->values()] + $request;
    }

    /** @param Collection<int, PurchaseOrder> $orders */
    public function orders(Collection $orders, User $reader): Collection
    {
        $lines = PurchaseOrderItem::query()->whereIn('purchase_order_id', $orders->pluck('id'))->get();
        $items = $this->items($lines->pluck('item_id'));
        $people = $this->people($orders->flatMap(fn ($o) => [$o->created_by, $o->approved_by]));
        $places = $this->places($orders->pluck('facility_id'));
        $suppliers = Supplier::query()->whereIn('id', $orders->pluck('supplier_id'))->pluck('name', 'id');

        return $orders->map(function (PurchaseOrder $o) use ($lines, $items, $people, $places, $suppliers, $reader) {
            $mine = $lines->where('purchase_order_id', $o->id);

            return $o->toArray() + [
                'supplier_name' => $suppliers[$o->supplier_id] ?? null, 'facility_name' => $places[$o->facility_id] ?? null,
                'created_by_name' => $people[$o->created_by] ?? null, 'approved_by_name' => $people[$o->approved_by] ?? null, 'mine' => $o->created_by === $reader->id,
                'allowed' => [
                    'approve' => $o->status === 'draft' && $o->created_by !== $reader->id && $reader->can('procurement.approve'),
                    'cancel' => in_array($o->status, ['draft', 'approved'], true) && ($reader->can('procurement.manage') || $reader->can('procurement.approve')),
                    'receive' => in_array($o->status, ['approved', 'partially_received'], true) && $reader->can('inventory.manage'),
                ],
                'items' => $mine->map(fn ($l) => $l->toArray() + $this->named($items, $l->item_id))->values(),
            ];
        })->values();
    }

    /** The deliveries of one order, the newest first. */
    public function receipts(PurchaseOrder $order): Collection
    {
        $notes = GoodsReceivedNote::query()->where('purchase_order_id', $order->id)->orderByDesc('id')->get();
        $lines = GoodsReceivedItem::query()->whereIn('grn_id', $notes->pluck('id'))->get();
        $items = $this->items($lines->pluck('item_id'));
        $batches = InventoryBatch::query()->whereIn('id', $lines->pluck('batch_id'))->get()->keyBy('id');
        $people = $this->people($notes->pluck('received_by'));
        $places = StockLocation::query()->whereIn('id', $notes->pluck('location_id'))->pluck('name', 'id');

        return $notes->map(fn (GoodsReceivedNote $n) => $n->toArray() + ['received_by_name' => $people[$n->received_by] ?? null, 'location_name' => $places[$n->location_id] ?? null,
            'items' => $lines->where('grn_id', $n->id)->map(fn ($l) => $l->toArray() + $this->named($items, $l->item_id)
                + ['batch_number' => $batches->get($l->batch_id)?->batch_number, 'expiry_date' => $batches->get($l->batch_id)?->expiry_date?->format('Y-m-d')])->values()])->values();
    }

    private function items(Collection $ids): Collection
    {
        return InventoryItem::query()->whereIn('id', $ids->unique())->get(['id', 'name', 'code', 'unit', 'track_expiry'])->keyBy('id');
    }

    private function named(Collection $items, string $id): array
    {
        $i = $items->get($id);

        return ['name' => $i?->name, 'code' => $i?->code, 'unit' => $i?->unit, 'track_expiry' => (bool) $i?->track_expiry];
    }

    private function people(Collection $ids): Collection
    {
        return User::query()->withTrashed()->whereIn('id', $ids->filter()->unique())->pluck('name', 'id');
    }

    private function places(Collection $ids): Collection
    {
        return Facility::query()->whereIn('id', $ids->unique())->pluck('name', 'id');
    }
}
