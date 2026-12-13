<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\MarketplaceMedicine;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Copies a coarse stock status from the pharmacy ledger into the marketplace tables. The public API only ever reads the copy.
 *  in_stock = unexpired stock above the item's reorder level; low = some, at or below it; out = none.
 * The status is a hint, not a promise: it is as old as `checked_at` and the page tells people to call to confirm.
 */
class MedicineAvailabilityService
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function refreshProfile(MarketplaceProfile $profile): int
    {
        return $this->tenant->runAs($profile->organization_id, function () use ($profile) {
            $n = 0;
            foreach (MarketplaceMedicine::query()->where('profile_id', $profile->id)->get() as $m) {
                // Re-read the formulary every time: the safety flag and the name must follow the pharmacy's own record.
                $med = DB::table('medications')->where('organization_id', $profile->organization_id)->where('id', $m->medication_id)->first();
                if (! $med || ! $med->is_active || $med->is_controlled) {
                    $m->status = 'unknown';                      // withdrawn or controlled: disappears from public search
                } else {
                    $m->public_name = trim($med->generic_name.' '.$med->strength);
                    $m->requires_prescription = (bool) $med->requires_prescription;
                    $m->status = $this->statusFor($profile, $m->medication_id);
                }
                $m->checked_at = now();
                $m->saveQuietly();      // a routine refresh is not an audit event; listing and unlisting are
                $n++;
            }

            return $n;
        });
    }

    public function refreshAll(): int
    {
        $total = 0;
        MarketplaceProfile::withoutGlobalScopes()->listed()->whereExists(fn ($q) => $q->selectRaw('1')->from('marketplace_medicines')->whereColumn('marketplace_medicines.profile_id', 'marketplace_profiles.id'))
            ->each(function ($p) use (&$total) {
                try {
                    $total += $this->refreshProfile($p);
                } catch (\Throwable $e) {
                    report($e);                                  // one bad profile must not stop everyone else's refresh
                }
            });

        return $total;
    }

    public function statusFor(MarketplaceProfile $profile, string $medicationId): string
    {
        $med = DB::table('medications')->where('organization_id', $profile->organization_id)->where('id', $medicationId)->where('is_active', true)->first();
        if (! $med) {
            return 'out';
        }
        $item = DB::table('inventory_items')->where('organization_id', $profile->organization_id)->where('id', $med->inventory_item_id)->first();
        $onHand = (string) (DB::table('stock_balances as b')->join('inventory_batches as ib', 'ib.id', '=', 'b.batch_id')->join('stock_locations as l', 'l.id', '=', 'b.location_id')
            ->where('b.organization_id', $profile->organization_id)->where('b.item_id', $med->inventory_item_id)->where('l.facility_id', $profile->facility_id)->where('l.is_active', true)
            ->where(fn ($q) => $q->whereNull('ib.expiry_date')->orWhere('ib.expiry_date', '>=', now()->format('Y-m-d')))
            ->sum('b.quantity'));
        if (bccomp($onHand ?: '0', '0', 3) <= 0) {
            return 'out';
        }

        return bccomp($onHand, (string) ($item->reorder_level ?? '0'), 3) > 0 ? 'in_stock' : 'low';
    }
}
