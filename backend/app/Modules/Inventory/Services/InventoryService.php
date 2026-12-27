<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Inventory\Exceptions\InventoryException;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockLocation;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stock is a LEDGER. `stock_movements` holds every change as a signed row and is append-only (database
 * triggers). `stock_balances` is derived and kept in step inside the same transaction; `reconcile()` recomputes
 * it from the ledger to prove they agree. A decrement is one atomic "UPDATE ... WHERE quantity >= n", so two
 * simultaneous dispenses can never both take the last unit, and a database trigger forbids negative balances.
 */
class InventoryService
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** Items that are not batch-tracked share one implicit batch so every stock row still has a batch. */
    public function defaultBatch(InventoryItem $item): InventoryBatch
    {
        return InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => 'DEFAULT']);
    }

    public function receive(InventoryItem $item, StockLocation $location, string $quantity, ?InventoryBatch $batch, string $reason, User $actor,
        ?string $refType = null, ?string $refId = null, ?string $note = null): InventoryBatch
    {
        $this->assertPositive($quantity);
        $batch ??= $this->defaultBatch($item);
        if ($item->track_expiry && ($batch->expiry_date === null || $batch->expiry_date->isPast() && ! $batch->expiry_date->isToday())) {
            throw new InventoryException('expiry_required', 'This item is expiry-tracked: stock needs a batch with a future expiry date.', 422);
        }
        $this->move($item->id, $batch->id, $location->id, $quantity, $reason, $actor, $refType, $refId, $note);

        return $batch;
    }

    /**
     * Take stock out first-expiry-first-out. Expired batches are never issued.
     *
     * @return array<int, array{batch: InventoryBatch, quantity: string}>
     */
    public function issue(InventoryItem $item, StockLocation $location, string $quantity, string $reason, User $actor,
        ?string $refType = null, ?string $refId = null, ?InventoryBatch $onlyBatch = null): array
    {
        $this->assertPositive($quantity);
        $rows = DB::table('stock_balances as b')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
            ->where('b.organization_id', $this->tenant->requireId())->where('b.item_id', $item->id)->where('b.location_id', $location->id)->where('b.quantity', '>', 0)
            ->where(fn ($q) => $q->whereNull('ib.expiry_date')->orWhere('ib.expiry_date', '>=', now()->format('Y-m-d')))
            ->when($onlyBatch, fn ($q) => $q->where('b.batch_id', $onlyBatch->id))
            ->orderByRaw('ib.expiry_date is null')->orderBy('ib.expiry_date')->orderBy('ib.created_at')
            ->get(['b.batch_id', 'b.quantity']);

        $available = $rows->reduce(fn ($c, $r) => bcadd($c, $this->fmt($r->quantity), 3), '0.000');
        if (bccomp($available, $this->fmt($quantity), 3) < 0) {
            throw new InventoryException('insufficient_stock', "Only {$available} {$item->unit} of {$item->name} is available (expired stock excluded).", 409,
                ['available' => $available, 'requested' => $this->fmt($quantity)]);
        }

        $remaining = $this->fmt($quantity);
        $allocations = [];
        foreach ($rows as $row) {
            if (bccomp($remaining, '0', 3) <= 0) {
                break;
            }
            $take = bccomp($this->fmt($row->quantity), $remaining, 3) < 0 ? $this->fmt($row->quantity) : $remaining;
            $this->move($item->id, $row->batch_id, $location->id, bcmul($take, '-1', 3), $reason, $actor, $refType, $refId, null);
            $allocations[] = ['batch' => InventoryBatch::query()->find($row->batch_id), 'quantity' => $take];
            $remaining = bcsub($remaining, $take, 3);
        }

        return $allocations;
    }

    public function adjust(InventoryItem $item, StockLocation $location, InventoryBatch $batch, string $delta, string $reasonCode, string $note, User $actor): StockAdjustment
    {
        if (bccomp($this->fmt($delta), '0', 3) === 0) {
            throw new InventoryException('zero_adjustment', 'An adjustment must change the quantity.', 422);
        }

        return DB::transaction(function () use ($item, $location, $batch, $delta, $reasonCode, $note, $actor) {
            $adjustment = StockAdjustment::query()->create(['location_id' => $location->id, 'item_id' => $item->id, 'batch_id' => $batch->id,
                'quantity_delta' => $this->fmt($delta), 'reason_code' => $reasonCode, 'note' => $note, 'actor_user_id' => $actor->id]);
            $this->move($item->id, $batch->id, $location->id, $this->fmt($delta), $reasonCode === 'opening' ? 'opening' : 'adjustment', $actor, 'stock_adjustment', $adjustment->id, $note);

            return $adjustment;
        });
    }

    /** Stock that is on the shelf but not in the book, in a batch the book may not know yet. Only ever adds, and only what can still be used. */
    public function enter(InventoryItem $item, StockLocation $location, string $batchNumber, ?string $expiry, string $quantity, string $reasonCode, string $note, User $actor): StockAdjustment
    {
        $this->assertPositive($quantity);
        if (($item->track_expiry && $expiry === null) || ($expiry !== null && $expiry < now()->format('Y-m-d'))) {
            throw new InventoryException('expiry_required', $expiry === null ? 'This item needs an expiry date.' : 'That batch has expired. Expired stock is not added.', 422);
        }

        return DB::transaction(function () use ($item, $location, $batchNumber, $expiry, $quantity, $reasonCode, $note, $actor) {
            $batch = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => $batchNumber], ['expiry_date' => $expiry]);
            if (! $batch->wasRecentlyCreated && $batch->expiry_date?->format('Y-m-d') !== $expiry) {
                throw new InventoryException('batch_expiry_mismatch', 'That batch number already exists with a different expiry date.', 422);
            }

            return $this->adjust($item, $location, $batch, $quantity, $reasonCode, $note, $actor);
        });
    }

    public function transfer(InventoryItem $item, StockLocation $from, StockLocation $to, string $quantity, User $actor, ?string $note = null): array
    {
        if ($from->id === $to->id) {
            throw new InventoryException('same_location', 'Choose a different destination.', 422);
        }

        return DB::transaction(function () use ($item, $from, $to, $quantity, $actor, $note) {
            $ref = (string) Str::ulid();
            $moved = $this->issue($item, $from, $quantity, 'transfer_out', $actor, 'transfer', $ref);
            foreach ($moved as $m) {
                $this->move($item->id, $m['batch']->id, $to->id, $m['quantity'], 'transfer_in', $actor, 'transfer', $ref, $note);
            }

            return $moved;
        });
    }

    /** Remove expired stock from a location (one ledger row per batch, reason 'expiry_writeoff'). */
    public function writeOffExpired(StockLocation $location, User $actor): int
    {
        return DB::transaction(function () use ($location, $actor) {
            $rows = DB::table('stock_balances as b')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
                ->where('b.organization_id', $this->tenant->requireId())->where('b.location_id', $location->id)->where('b.quantity', '>', 0)
                ->whereNotNull('ib.expiry_date')->where('ib.expiry_date', '<', now()->format('Y-m-d'))->get(['b.item_id', 'b.batch_id', 'b.quantity']);
            foreach ($rows as $r) {
                $this->move($r->item_id, $r->batch_id, $location->id, bcmul($this->fmt($r->quantity), '-1', 3), 'expiry_writeoff', $actor, null, null, 'Expired stock written off');
            }

            return $rows->count();
        });
    }

    /** Recompute every balance from the ledger and report disagreements (should always be empty). */
    public function reconcile(?array $facilityIds = null): array
    {
        $locations = $facilityIds === null ? null : DB::table('stock_locations')->where('organization_id', $this->tenant->requireId())->whereIn('facility_id', $facilityIds)->pluck('id');
        $ledger = DB::table('stock_movements')->where('organization_id', $this->tenant->requireId())->when($locations !== null, fn ($q) => $q->whereIn('location_id', $locations))
            ->selectRaw('batch_id, location_id, sum(quantity_delta) as total')->groupBy('batch_id', 'location_id')->get()
            ->mapWithKeys(fn ($r) => [$r->batch_id.'|'.$r->location_id => $this->fmt($r->total)]);
        $balances = DB::table('stock_balances')->where('organization_id', $this->tenant->requireId())->when($locations !== null, fn ($q) => $q->whereIn('location_id', $locations))->get()
            ->mapWithKeys(fn ($r) => [$r->batch_id.'|'.$r->location_id => $this->fmt($r->quantity)]);

        $problems = [];
        foreach ($ledger->keys()->merge($balances->keys())->unique() as $key) {
            $l = $ledger[$key] ?? '0.000';
            $b = $balances[$key] ?? '0.000';
            if (bccomp($l, $b, 3) !== 0) {
                [$batch, $location] = explode('|', $key);
                $problems[] = ['batch_id' => $batch, 'location_id' => $location, 'ledger' => $l, 'balance' => $b];
            }
        }

        return $problems;
    }

    /** Total on hand of an item across a facility's locations (expired stock excluded). */
    public function onHand(string $itemId, ?string $facilityId = null, bool $includeExpired = false): string
    {
        $q = DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
            ->where('b.organization_id', $this->tenant->requireId())->where('b.item_id', $itemId)
            ->when($facilityId, fn ($x) => $x->where('l.facility_id', $facilityId))
            ->when(! $includeExpired, fn ($x) => $x->where(fn ($y) => $y->whereNull('ib.expiry_date')->orWhere('ib.expiry_date', '>=', now()->format('Y-m-d'))));

        return $this->fmt($q->sum('b.quantity'));
    }

    // ------------------------------------------------------------------ internals

    private function move(string $itemId, string $batchId, string $locationId, string $delta, string $reason, User $actor, ?string $refType, ?string $refId, ?string $note): void
    {
        $orgId = $this->tenant->requireId();
        $delta = $this->fmt($delta);

        if (bccomp($delta, '0', 3) > 0) {
            DB::table('stock_balances')->insertOrIgnore(['id' => (string) Str::ulid(), 'organization_id' => $orgId, 'item_id' => $itemId, 'batch_id' => $batchId,
                'location_id' => $locationId, 'quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('stock_balances')->where('batch_id', $batchId)->where('location_id', $locationId)->where('organization_id', $orgId)
                ->update(['quantity' => DB::raw('quantity + '.$delta), 'updated_at' => now()]);
        } else {
            $take = ltrim($delta, '-');
            $updated = DB::table('stock_balances')->where('batch_id', $batchId)->where('location_id', $locationId)->where('organization_id', $orgId)
                ->where('quantity', '>=', $take)->update(['quantity' => DB::raw('quantity - '.$take), 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new InventoryException('insufficient_stock', 'Not enough stock in that batch and location.', 409);
            }
        }

        DB::table('stock_movements')->insert(['organization_id' => $orgId, 'item_id' => $itemId, 'batch_id' => $batchId, 'location_id' => $locationId,
            'quantity_delta' => $delta, 'reason' => $reason, 'reference_type' => $refType, 'reference_id' => $refId, 'actor_user_id' => $actor->id,
            'note' => $note, 'created_at' => now()]);
    }

    private function assertPositive(string $quantity): void
    {
        if (! is_numeric($quantity) || bccomp($this->fmt($quantity), '0', 3) <= 0) {
            throw new InventoryException('invalid_quantity', 'Quantity must be greater than zero.', 422);
        }
    }

    public function fmt(mixed $value): string
    {
        return number_format((float) $value, 3, '.', '');
    }
}
