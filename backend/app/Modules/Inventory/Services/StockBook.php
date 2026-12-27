<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\InventoryItem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What the stock pages show, read from the ledger's balances. Nothing here changes stock. */
class StockBook
{
    /** Stock that expires within this many days is pointed out. */
    public const SOON_DAYS = 90;

    /** The most lines in one answer. Beyond it the person searches. */
    private const LINES = 300;

    public function __construct(private readonly TenantContext $tenant, private readonly InventoryService $inventory) {}

    /**
     * Every item with what one facility has of it. Expired stock is counted apart, because it cannot be used.
     *
     * @return array{data: Collection<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function overview(string $facilityId, ?string $q, string $show): array
    {
        $today = now()->format('Y-m-d');
        $soon = now()->addDays(self::SOON_DAYS)->format('Y-m-d');
        $places = DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
            ->where('b.organization_id', $this->tenant->requireId())->where('l.facility_id', $facilityId)->where('b.quantity', '>', 0)->orderBy('l.name')
            ->groupBy('b.item_id', 'l.id', 'l.name')
            ->selectRaw('b.item_id, l.id as location_id, l.name, sum(case when ib.expiry_date is null or ib.expiry_date >= ? then b.quantity else 0 end) as usable, '
                .'sum(case when ib.expiry_date < ? then b.quantity else 0 end) as expired, min(case when ib.expiry_date >= ? then ib.expiry_date end) as next_expiry', [$today, $today, $today])
            ->get()->groupBy('item_id');
        $coming = $this->coming([$facilityId]);

        $all = InventoryItem::query()->orderBy('name')->orderBy('id')->get()->map(function (InventoryItem $i) use ($places, $coming, $soon) {
            $here = $places->get($i->id, collect());
            $onHand = $this->inventory->fmt($here->sum('usable'));

            return $this->card($i) + $this->standing($i, $onHand, $here->sum('expired'), $coming[$i->id] ?? 0, $here->pluck('next_expiry')->filter()->min(), $soon) + [
                'places' => $here->map(fn ($p) => ['location_id' => $p->location_id, 'name' => $p->name, 'on_hand' => $this->inventory->fmt($p->usable), 'expired' => $this->inventory->fmt($p->expired)])->values()];
        });
        // One that is no longer used is still shown for as long as some of it is there.
        $used = $all->filter(fn ($i) => $i['is_active'] || (float) $i['on_hand'] + (float) $i['expired'] > 0);
        $rows = match ($show) {
            'low' => $used->where('low', true),
            'unused' => $all->where('is_active', false),
            default => $used,
        };
        if ($q !== null && trim($q) !== '') {
            $rows = $rows->filter(fn ($i) => mb_stripos($i['name'], trim($q)) !== false || mb_stripos($i['code'], trim($q)) === 0);
        }

        return ['data' => $rows->take(self::LINES)->values(), 'meta' => ['items' => $used->count(), 'low' => $used->where('low', true)->count(), 'unused' => $all->where('is_active', false)->count(),
            'more' => $rows->count() > self::LINES, 'soon_days' => self::SOON_DAYS]];
    }

    /**
     * One item: what is where, batch by batch, and what happened to it last.
     *
     * @param  array<int, string>|null  $facilityIds  null for someone who works everywhere
     */
    public function item(InventoryItem $item, ?array $facilityIds): array
    {
        $today = now()->format('Y-m-d');
        $stock = DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')
            ->where('b.organization_id', $this->tenant->requireId())->where('b.item_id', $item->id)->where('b.quantity', '>', 0)->when($facilityIds !== null, fn ($x) => $x->whereIn('l.facility_id', $facilityIds))
            ->orderByRaw('ib.expiry_date is null')->orderBy('ib.expiry_date')->orderBy('l.name')
            ->get(['b.location_id', 'l.name as location', 'l.facility_id', 'l.is_active as location_active', 'b.batch_id', 'ib.batch_number', 'ib.expiry_date', 'b.quantity']);

        $usable = $stock->filter(fn ($s) => $s->expiry_date === null || substr($s->expiry_date, 0, 10) >= $today);

        return $this->card($item) + $this->standing($item, $this->inventory->fmt($usable->sum('quantity')), $stock->sum('quantity') - $usable->sum('quantity'), $this->coming($facilityIds)[$item->id] ?? 0,
            $usable->pluck('expiry_date')->filter()->min(), now()->addDays(self::SOON_DAYS)->format('Y-m-d')) + [
            'stock' => $stock->map(fn ($s) => ['location_id' => $s->location_id, 'location' => $s->location, 'facility_id' => $s->facility_id, 'location_active' => (bool) $s->location_active, 'batch_id' => $s->batch_id,
                'batch_number' => $s->batch_number, 'expiry_date' => $s->expiry_date ? substr($s->expiry_date, 0, 10) : null, 'expired' => $s->expiry_date !== null && substr($s->expiry_date, 0, 10) < $today,
                'quantity' => $this->inventory->fmt($s->quantity)]),
            'movements' => $this->movements(fn (Builder $m) => $m->where('m.item_id', $item->id), $facilityIds, 60),
        ];
    }

    /**
     * Lines of the ledger, the newest first, with names in place of ids. What a dispensing or a sale belonged to is not said: that is the patient's business.
     *
     * @param  array<int, string>|null  $facilityIds
     */
    public function movements(callable $which, ?array $facilityIds, int $limit): Collection
    {
        $query = DB::table('stock_movements as m')->join('stock_locations as l', 'l.id', '=', 'm.location_id')->join('inventory_batches as ib', 'ib.id', '=', 'm.batch_id')
            ->join('inventory_items as i', 'i.id', '=', 'm.item_id')->leftJoin('users as u', 'u.id', '=', 'm.actor_user_id')
            ->where('m.organization_id', $this->tenant->requireId())->when($facilityIds !== null, fn ($x) => $x->whereIn('l.facility_id', $facilityIds))->orderByDesc('m.id')->limit($limit);
        $which($query);

        return $query->get(['m.id', 'm.item_id', 'm.batch_id', 'm.location_id', 'm.quantity_delta', 'm.reason', 'm.reference_type', 'm.reference_id', 'm.actor_user_id', 'm.note', 'm.created_at',
            'i.name as item_name', 'i.unit', 'ib.batch_number', 'l.name as location', 'u.name as actor_name']);
    }

    /** How much is still to be delivered of each item, from orders that were approved. */
    private function coming(?array $facilityIds): Collection
    {
        return DB::table('purchase_order_items as poi')->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')->where('poi.organization_id', $this->tenant->requireId())
            ->when($facilityIds !== null, fn ($x) => $x->whereIn('po.facility_id', $facilityIds))->whereIn('po.status', ['approved', 'partially_received'])->groupBy('poi.item_id')
            ->selectRaw('poi.item_id, sum(poi.quantity_ordered - poi.quantity_received) as open')->pluck('open', 'item_id');
    }

    /** Whether there is enough, in the same words on the list and on the item's own page. */
    private function standing(InventoryItem $i, string $onHand, mixed $expired, mixed $coming, ?string $next, string $soon): array
    {
        $level = $this->inventory->fmt($i->reorder_level);
        $next = $next === null ? null : substr($next, 0, 10);

        return ['on_hand' => $onHand, 'expired' => $this->inventory->fmt($expired), 'on_order' => $this->inventory->fmt($coming), 'low' => $i->is_active && (float) $level > 0 && bccomp($onHand, $level, 3) <= 0,
            'next_expiry' => $next, 'expires_soon' => $next !== null && $next <= $soon];
    }

    private function card(InventoryItem $i): array
    {
        return ['id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'type' => $i->type, 'unit' => $i->unit, 'reorder_level' => $this->inventory->fmt($i->reorder_level),
            'track_expiry' => $i->track_expiry, 'is_active' => $i->is_active];
    }
}
