<?php

namespace App\Modules\Operations\Services;

use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\BedDayCharge;
use App\Modules\Operations\Models\Ward;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bed-day charges. A stay is charged per calendar day present, counting the day of admission and not the day of discharge, with a minimum of one day:
 * admitted Monday and discharged Thursday is Monday, Tuesday and Wednesday; admitted and discharged the same day is one day. (Server time zone.)
 * Each day becomes one row at the rate of the ward the patient was in when it was accrued, so a later change of rate or ward never changes a charged
 * day. A ward with no rate records its days at 0 so they are never back-charged once a rate is set. Accrual is idempotent (one row per day, enforced by
 * a unique index) and runs on transfer, on discharge, daily by schedule, and before billing.
 */
class BedDayService
{
    /** @return int days newly accrued */
    public function accrue(Admission $admission, ?Carbon $asOf = null): int
    {
        $admitted = Carbon::parse($admission->admitted_at)->startOfDay();
        if ($admission->status === 'discharged' && $admission->discharged_at) {
            $last = Carbon::parse($admission->discharged_at)->startOfDay()->subDay();
            if ($last->lt($admitted)) {
                $last = $admitted->copy();                           // the minimum of one day
            }
        } else {
            $last = ($asOf ?? now())->copy()->startOfDay();
        }

        $already = BedDayCharge::query()->where('admission_id', $admission->id)->max('charge_date');
        $first = $already ? Carbon::parse($already)->addDay()->startOfDay() : $admitted->copy();
        if ($first->gt($last)) {
            return 0;
        }
        $rate = (int) (Ward::query()->whereKey($admission->ward_id)->value('daily_rate_minor') ?? 0);

        $n = 0;
        DB::transaction(function () use ($admission, $first, $last, $rate, &$n) {
            for ($d = $first->copy(); $d->lte($last); $d->addDay()) {
                $n += DB::table('bed_day_charges')->insertOrIgnore(['id' => (string) Str::ulid(), 'organization_id' => $admission->organization_id, 'admission_id' => $admission->id,
                    'ward_id' => $admission->ward_id, 'charge_date' => $d->toDateString(), 'rate_minor' => $rate, 'created_at' => now()]);
            }
        });

        return $n;
    }

    /** Charges not yet on a live invoice and worth billing (rate above zero). */
    public function unbilled(Admission $admission)
    {
        return BedDayCharge::query()->where('admission_id', $admission->id)->where('rate_minor', '>', 0)->orderBy('charge_date')->get()->filter(function ($c) {
            if ($c->invoice_item_id === null) {
                return true;
            }
            $status = DB::table('invoice_items as ii')->join('invoices as inv', 'inv.id', '=', 'ii.invoice_id')->where('ii.id', $c->invoice_item_id)->value('inv.status');

            return $status === null || $status === 'void';           // the line was removed from a draft or its invoice was voided
        })->values();
    }
}
