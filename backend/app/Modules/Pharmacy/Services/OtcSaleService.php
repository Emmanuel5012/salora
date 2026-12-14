<?php

namespace App\Modules\Pharmacy\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Inventory\Exceptions\InventoryException;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Pharmacy\Exceptions\PharmacyException;
use App\Modules\Pharmacy\Models\Dispensation;
use App\Modules\Pharmacy\Models\DispensationItem;
use App\Modules\Pharmacy\Models\DispensationVoid;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What happens to an over-the-counter sale after it was made: voiding it (reversing the stock), its receipt, and the till summary.
 *
 * The sale itself is append-only. A void is a separate row, once per sale (a unique index backs the check), and the stock comes back as a new
 * ledger movement, never by editing the old one. Money is not moved here: the sale records how the customer paid at the counter and the void records
 * how it was handed back, so the till can be reconciled. Neither is a ledger posting.
 */
class OtcSaleService
{
    public function __construct(private readonly InventoryService $inventory, private readonly AuditLogger $audit) {}

    /**
     * Void a sale: every unit goes back on the shelf (`restock`) or is recorded as returned but not resellable (`write_off`: the stock stays out, which is
     * right for medicine that has left the pharmacy's control). Refused outside the window, when a different person must void and this is the seller,
     * and when the sale is on a live invoice.
     */
    public function void(Dispensation $sale, string $reason, string $disposition, ?string $refundMethod, ?string $refundReference, User $actor): DispensationVoid
    {
        return DB::transaction(function () use ($sale, $reason, $disposition, $refundMethod, $refundReference, $actor) {
            $sale = Dispensation::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->type !== 'otc') {
                throw new PharmacyException('not_a_sale', 'Only over-the-counter sales can be voided here. A prescription dispensing is corrected through the prescription.', 422);
            }
            if (DispensationVoid::query()->where('dispensation_id', $sale->id)->exists()) {
                throw new PharmacyException('already_voided', 'This sale has already been voided.', 409);
            }
            $hours = (int) config('salora.pharmacy.otc_void_window_hours', 24);
            $created = Carbon::parse($sale->created_at);
            if ($hours <= 0 || $created->copy()->addHours($hours)->isPast()) {
                throw new PharmacyException('void_window_passed', "A sale can only be voided within {$hours} hours of being made.", 409);
            }
            if (config('salora.pharmacy.void_requires_other_person', false) && (int) $sale->dispensed_by === $actor->id) {
                throw new PharmacyException('other_person_required', 'A sale must be voided by someone other than the person who made it.', 403);
            }

            $items = DispensationItem::query()->where('dispensation_id', $sale->id)->get();
            $billed = DB::table('invoice_items as ii')->join('invoices as inv', 'inv.id', '=', 'ii.invoice_id')->where('ii.organization_id', $sale->organization_id)
                ->where('ii.source_type', 'dispensation_item')->whereIn('ii.source_id', $items->pluck('id'))->where('inv.status', '!=', 'void')->exists();
            if ($billed) {
                throw new PharmacyException('already_billed', 'This sale is on an invoice. Void or adjust the invoice first.', 409);
            }

            $paid = (int) ($sale->paid_minor ?? $this->total($items));
            if ($paid > 0) {
                if (! in_array($refundMethod, PharmacyService::PAYMENT_METHODS, true)) {
                    throw new PharmacyException('refund_method_required', 'Say how the money was handed back: '.implode(', ', PharmacyService::PAYMENT_METHODS).'.', 422);
                }
                if ($refundMethod !== 'cash' && ($refundReference === null || trim($refundReference) === '')) {
                    throw new PharmacyException('refund_reference_required', 'Give the card terminal or transfer reference for a non-cash refund.', 422);
                }
            }

            if ($disposition === 'restock') {
                $location = StockLocation::query()->findOrFail($sale->location_id);
                foreach ($items as $i) {
                    $med = Medication::query()->findOrFail($i->medication_id);
                    try {
                        $this->inventory->receive(InventoryItem::query()->findOrFail($med->inventory_item_id), $location, $this->inventory->fmt($i->quantity),
                            InventoryBatch::query()->findOrFail($i->batch_id), 'sale_return', $actor, 'dispensation', $sale->id, 'Void of '.($sale->sale_number ?? 'sale'));
                    } catch (InventoryException $e) {
                        throw new PharmacyException($e->errorCode === 'expiry_required' ? 'batch_expired' : $e->errorCode,
                            $e->errorCode === 'expiry_required' ? "{$med->generic_name} is from a batch that has expired: record the return as a write-off instead." : $e->getMessage(), 422);
                    }
                }
            }

            $void = DispensationVoid::query()->create(['dispensation_id' => $sale->id, 'reason' => $reason, 'disposition' => $disposition,
                'refund_method' => $paid > 0 ? $refundMethod : null, 'refund_reference' => $paid > 0 && $refundReference !== null ? trim($refundReference) : null,
                'refunded_minor' => $paid, 'voided_by' => $actor->id, 'voided_at' => now()]);
            $this->audit->record('pharmacy.sale_voided', ['entity_type' => 'dispensation', 'entity_id' => $sale->id, 'facility_id' => $sale->facility_id,
                'justification' => $reason, 'changes' => ['disposition' => $disposition, 'refunded_minor' => $paid]]);

            return $void;
        });
    }

    /** @return array<string, mixed> the sale as a list/detail row */
    public function present(Dispensation $sale, bool $withItems = false): array
    {
        $items = DispensationItem::query()->where('dispensation_id', $sale->id)->get();
        $void = DispensationVoid::query()->where('dispensation_id', $sale->id)->first();
        $row = ['id' => $sale->id, 'sale_number' => $sale->sale_number, 'facility_id' => $sale->facility_id, 'location_id' => $sale->location_id, 'patient_id' => $sale->patient_id,
            'sold_by' => $sale->dispensed_by, 'created_at' => $sale->created_at, 'total_minor' => $sale->paid_minor !== null ? (int) $sale->paid_minor : $this->total($items),
            'payment_method' => $sale->payment_method, 'payment_reference' => $sale->payment_reference, 'status' => $void ? 'voided' : 'active',
            'void' => $void ? ['reason' => $void->reason, 'disposition' => $void->disposition, 'voided_by' => $void->voided_by, 'voided_at' => $void->voided_at,
                'refund_method' => $void->refund_method, 'refunded_minor' => (int) $void->refunded_minor] : null];

        return $withItems ? $row + ['items' => $this->lines($items)] : $row;
    }

    /** The slip handed to the customer, built from the stored sale on every request. @return array<string, mixed> */
    public function receipt(Dispensation $sale): array
    {
        $items = DispensationItem::query()->where('dispensation_id', $sale->id)->get();
        $facility = Facility::query()->find($sale->facility_id);
        $patient = $sale->patient_id ? Patient::query()->find($sale->patient_id) : null;
        $row = $this->present($sale, withItems: true);

        return ['type' => 'otc_sale_receipt', 'number' => $sale->sale_number, 'issued_at' => Carbon::parse($sale->created_at)->toIso8601String(), 'currency' => $sale->currency,
            'seller' => ['organization' => DB::table('organizations')->where('id', $sale->organization_id)->value('name'), 'facility' => $facility?->name,
                'address' => $facility ? trim(implode(', ', array_filter([$facility->address_line, $facility->city, $facility->state]))) : null],
            'served_by' => User::query()->whereKey($sale->dispensed_by)->value('name'),
            'customer' => $patient ? ['mrn' => $patient->mrn, 'name' => trim($patient->first_name.' '.$patient->last_name)] : null,
            'items' => $row['items'], 'total_minor' => $row['total_minor'],
            'payment' => ['method' => $sale->payment_method, 'reference' => $sale->payment_reference, 'paid_minor' => $sale->paid_minor !== null ? (int) $sale->paid_minor : null],
            'status' => $row['status'], 'void' => $row['void']];
    }

    /**
     * The till summary for one day (server time) over the given facilities: what was sold and taken by payment method, and what was voided and handed back.
     * Sales made before payments were recorded have no tender and are counted separately instead of being guessed at.
     *
     * @param  array<int,string>|null  $facilityIds  null = every facility of the organization
     * @return array<string, mixed>
     */
    public function summary(Carbon $day, ?array $facilityIds): array
    {
        $sales = Dispensation::query()->where('type', 'otc')->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->when($facilityIds !== null, fn ($q) => $q->whereIn('facility_id', $facilityIds))->get();
        $voids = DispensationVoid::query()->whereIn('dispensation_id', $sales->pluck('id'))->get()->keyBy('dispensation_id');

        $active = $sales->reject(fn ($s) => $voids->has($s->id));
        $byMethod = [];
        foreach ($active->whereNotNull('paid_minor') as $s) {
            $byMethod[$s->payment_method] = ($byMethod[$s->payment_method] ?? 0) + (int) $s->paid_minor;
        }
        ksort($byMethod);
        $gross = (int) $sales->sum(fn ($s) => (int) $s->paid_minor);
        $refunded = (int) $voids->sum('refunded_minor');

        return ['date' => $day->toDateString(), 'sales_count' => $sales->count(), 'voided_count' => $voids->count(), 'gross_minor' => $gross, 'refunded_minor' => $refunded,
            'net_minor' => $gross - $refunded, 'by_payment_method_minor' => $byMethod, 'sales_without_payment_record' => $sales->whereNull('paid_minor')->count(),
            'currency' => 'NGN'];
    }

    /** @param \Illuminate\Support\Collection<int, DispensationItem> $items */
    private function total($items): int
    {
        return (int) $items->reduce(fn ($c, $i) => $c + (int) round((float) bcmul((string) $i->quantity, (string) ($i->unit_price_minor ?? 0), 3)), 0);
    }

    /** One line per medicine (a sale that drew on two batches is still one line). @param \Illuminate\Support\Collection<int, DispensationItem> $items */
    private function lines($items): array
    {
        $meds = Medication::query()->whereIn('id', $items->pluck('medication_id')->unique())->get()->keyBy('id');

        return $items->groupBy('medication_id')->map(function ($rows, $medId) use ($meds) {
            $m = $meds[$medId] ?? null;
            $qty = $rows->reduce(fn ($c, $r) => bcadd($c, (string) $r->quantity, 3), '0.000');
            $unit = (int) ($rows->first()->unit_price_minor ?? 0);

            return ['medication_id' => $medId, 'medication' => $m ? trim($m->generic_name.' '.$m->strength) : null, 'quantity' => $qty, 'unit_price_minor' => $unit,
                'line_total_minor' => (int) round((float) bcmul($qty, (string) $unit, 3))];
        })->values()->all();
    }
}
