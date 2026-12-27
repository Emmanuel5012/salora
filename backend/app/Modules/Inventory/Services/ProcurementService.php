<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Inventory\Exceptions\InventoryException;
use App\Modules\Inventory\Models\GoodsReceivedItem;
use App\Modules\Inventory\Models\GoodsReceivedNote;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\PurchaseOrderItem;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\PurchaseRequestItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Purchase request -> approval -> purchase order -> approval -> goods received (into the stock ledger). */
class ProcurementService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSequence $sequences,
        private readonly InventoryService $inventory,
    ) {}

    public function createRequest(string $facilityId, array $items, ?string $notes, User $actor): PurchaseRequest
    {
        return DB::transaction(function () use ($facilityId, $items, $notes, $actor) {
            $request = PurchaseRequest::query()->create(['facility_id' => $facilityId, 'requested_by' => $actor->id, 'status' => 'submitted', 'notes' => $notes]);
            foreach ($items as $i) {
                PurchaseRequestItem::query()->create(['request_id' => $request->id, 'item_id' => $i['item_id'], 'quantity' => $this->positive($i['quantity']), 'notes' => $i['notes'] ?? null]);
            }

            return $request;
        });
    }

    /** Separation of duties: nobody approves their own request. */
    public function decideRequest(PurchaseRequest $request, string $decision, ?string $note, User $actor): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $decision, $note, $actor) {
            $request = PurchaseRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();   // two deciders cannot race
            if ($request->status !== 'submitted') {
                throw new InventoryException('invalid_transition', "A {$request->status} request cannot be decided.", 409);
            }
            if ($request->requested_by === $actor->id) {
                throw new InventoryException('self_approval', 'You cannot approve or reject your own request.', 403);
            }
            $request->fill(['status' => $decision === 'approve' ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note])->save();

            return $request;
        });
    }

    public function createOrder(array $data, array $items, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $items, $actor) {
            if (! empty($data['request_id'])) {
                $request = PurchaseRequest::query()->lockForUpdate()->findOrFail($data['request_id']);
                // A request can only be ordered for its own facility, by someone who may act there.
                $member = $this->tenant->membership();       // nobody, when the system itself does it (the demo loader)
                if ($request->facility_id !== $data['facility_id'] || ($member && ! $member->canAccessFacility($request->facility_id))) {
                    throw new InventoryException('request_facility_mismatch', 'That purchase request belongs to a different facility.', 422);
                }
                if ($request->status !== 'approved') {
                    throw new InventoryException('request_not_approved', 'Only an approved purchase request can be ordered.', 409);
                }
                $request->forceFill(['status' => 'ordered'])->save();
            }
            $order = new PurchaseOrder($data + ['po_number' => 'PO-'.str_pad((string) $this->sequences->next($this->tenant->requireId(), 'po'), 6, '0', STR_PAD_LEFT),
                'status' => 'draft', 'created_by' => $actor->id]);
            $total = '0';
            $order->total_minor = 0;
            $order->save();
            foreach ($items as $i) {
                $qty = $this->positive($i['quantity']);
                PurchaseOrderItem::query()->create(['purchase_order_id' => $order->id, 'item_id' => $i['item_id'], 'quantity_ordered' => $qty,
                    'quantity_received' => 0, 'unit_cost_minor' => $i['unit_cost_minor']]);
                $total = bcadd($total, bcmul($qty, (string) $i['unit_cost_minor'], 3), 3);
            }
            $order->forceFill(['total_minor' => (int) round((float) $total)])->save();

            return $order;
        });
    }

    public function approveOrder(PurchaseOrder $order, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $actor) {
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'draft') {
                throw new InventoryException('invalid_transition', "A {$order->status} order cannot be approved.", 409);
            }
            if ($order->created_by === $actor->id) {
                throw new InventoryException('self_approval', 'You cannot approve a purchase order you created.', 403);
            }
            $order->fill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()])->save();

            return $order;
        });
    }

    public function cancelOrder(PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($order) {
            // receive() locks the same row, so a cancel and a delivery cannot both succeed.
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['draft', 'approved'], true) || GoodsReceivedNote::query()->where('purchase_order_id', $order->id)->exists()) {
                throw new InventoryException('cannot_cancel', 'An order with receipts cannot be cancelled.', 409);
            }
            $order->forceFill(['status' => 'cancelled'])->save();
            // What was asked for is still needed, so it can be ordered again, from somebody else for instance.
            if ($order->request_id) {
                PurchaseRequest::query()->whereKey($order->request_id)->where('status', 'ordered')->first()?->forceFill(['status' => 'approved'])->save();
            }

            return $order;
        });
    }

    /**
     * Record a delivery. Creates (or tops up) batches, writes receipt movements into the ledger, and issues an
     * immutable goods-received note. Over-receipt is refused.
     *
     * @param  array<int, array{po_item_id: string, quantity: string|float|int, batch_number: string, expiry_date?: ?string, unit_cost_minor?: ?int}>  $lines
     */
    public function receive(PurchaseOrder $order, StockLocation $location, array $lines, ?string $notes, User $actor): GoodsReceivedNote
    {
        return DB::transaction(function () use ($order, $location, $lines, $notes, $actor) {
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['approved', 'partially_received'], true)) {
                throw new InventoryException('order_not_receivable', "A {$order->status} order cannot receive goods.", 409);
            }
            if (! $location->is_active) {
                throw new InventoryException('location_inactive', 'That stock location is no longer in use.', 422);
            }
            if ($location->facility_id !== $order->facility_id) {
                throw new InventoryException('wrong_facility', 'Goods must be received into a location at the ordering facility.', 422);
            }

            $grn = GoodsReceivedNote::query()->create(['purchase_order_id' => $order->id, 'location_id' => $location->id, 'received_by' => $actor->id, 'notes' => $notes,
                'received_at' => now(), 'grn_number' => 'GRN-'.str_pad((string) $this->sequences->next($this->tenant->requireId(), 'grn'), 6, '0', STR_PAD_LEFT)]);

            foreach ($lines as $line) {
                $poItem = PurchaseOrderItem::query()->where('purchase_order_id', $order->id)->lockForUpdate()->findOrFail($line['po_item_id']);
                $qty = $this->inventory->fmt($line['quantity']);
                $remaining = bcsub($this->inventory->fmt($poItem->quantity_ordered), $this->inventory->fmt($poItem->quantity_received), 3);
                if (bccomp($qty, '0', 3) <= 0 || bccomp($qty, $remaining, 3) > 0) {
                    throw new InventoryException('over_receipt', "Quantity must be between 0 and the outstanding {$remaining}.", 422, ['outstanding' => $remaining]);
                }

                $item = InventoryItem::query()->findOrFail($poItem->item_id);
                $batch = InventoryBatch::query()->where('item_id', $item->id)->where('batch_number', $line['batch_number'])->first();
                if ($batch && ($line['expiry_date'] ?? null) && $batch->expiry_date?->format('Y-m-d') !== $line['expiry_date']) {
                    throw new InventoryException('batch_expiry_mismatch', 'That batch number already exists with a different expiry date.', 422);
                }
                $batch ??= InventoryBatch::query()->create(['item_id' => $item->id, 'batch_number' => $line['batch_number'], 'expiry_date' => $line['expiry_date'] ?? null,
                    'supplier_id' => $order->supplier_id, 'unit_cost_minor' => $poItem->unit_cost_minor]);   // valuation follows the ORDER, never the receiver's input

                $this->inventory->receive($item, $location, $qty, $batch, 'receipt', $actor, 'goods_received_note', $grn->id);
                GoodsReceivedItem::query()->create(['grn_id' => $grn->id, 'po_item_id' => $poItem->id, 'item_id' => $item->id, 'batch_id' => $batch->id,
                    'quantity' => $qty, 'unit_cost_minor' => $poItem->unit_cost_minor]);
                $poItem->forceFill(['quantity_received' => bcadd($this->inventory->fmt($poItem->quantity_received), $qty, 3)])->save();
            }

            $outstanding = PurchaseOrderItem::query()->where('purchase_order_id', $order->id)->get()
                ->contains(fn ($i) => bccomp($this->inventory->fmt($i->quantity_received), $this->inventory->fmt($i->quantity_ordered), 3) < 0);
            $order->forceFill(['status' => $outstanding ? 'partially_received' : 'received'])->save();

            return $grn;
        });
    }

    /** Normalise a client quantity (floats, exponents) to 3 decimals and refuse anything that rounds to zero. */
    private function positive(mixed $quantity): string
    {
        $q = $this->inventory->fmt($quantity);
        if (! is_numeric($quantity) || bccomp($q, '0', 3) <= 0) {
            throw new InventoryException('invalid_quantity', 'Quantities must be at least 0.001.', 422);
        }

        return $q;
    }
}
