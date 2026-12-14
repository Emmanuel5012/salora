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
use App\Modules\Finance\Services\LedgerService;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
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
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
        private readonly LedgerService $ledger,
        private readonly NumberSequence $numbers,
        private readonly TenantContext $tenant,
        private readonly SupervisorApproval $supervisors,
        private readonly CashShiftService $shifts,
    ) {}

    /**
     * Void a sale: every unit goes back on the shelf (`restock`) or is recorded as returned but not resellable (`write_off`: the stock stays out, which is
     * right for medicine that has left the pharmacy's control). Refused outside the window, when a different person must void and this is the seller,
     * and when the sale is on a live invoice.
     */
    public function void(Dispensation $sale, string $reason, string $disposition, ?string $refundMethod, ?string $refundReference, User $actor, array $approval = []): DispensationVoid
    {
        return DB::transaction(function () use ($sale, $reason, $disposition, $refundMethod, $refundReference, $actor, $approval) {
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

            if (DB::table('dispensation_returns')->where('organization_id', $sale->organization_id)->where('dispensation_id', $sale->id)->exists()) {
                throw new PharmacyException('has_returns', 'Part of this sale was already returned. Return the rest of the goods instead of voiding it.', 409);
            }
            $approvedBy = config('salora.pharmacy.void_requires_supervisor', false)
                ? $this->supervisors->confirm($approval['supervisor_membership_id'] ?? null, $approval['supervisor_password'] ?? null, $sale->facility_id, $actor, 'A void') : null;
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
                'refunded_minor' => $paid, 'voided_by' => $actor->id, 'voided_at' => now(), 'shift_id' => $this->shifts->currentFor($sale->facility_id, $actor), 'approved_by' => $approvedBy]);
            $this->reverseInLedger($sale, $sale->gross_minor !== null ? (int) $sale->gross_minor : $paid, (int) $sale->discount_minor, (int) $sale->vat_minor, $paid, $refundMethod, "otc.void:{$sale->id}", "Void of {$sale->sale_number}", $actor);
            $this->audit->record('pharmacy.sale_voided', ['entity_type' => 'dispensation', 'entity_id' => $sale->id, 'facility_id' => $sale->facility_id,
                'justification' => $reason, 'changes' => ['disposition' => $disposition, 'refunded_minor' => $paid]]);

            return $void;
        });
    }

    /**
     * Take back some of the goods from a sale. Each line says how much of what was sold is coming back (never more than is still out); the refund is those goods
     * at what the customer paid for them, less their share of any discount, plus their share of any VAT. The goods go back on the shelf (restock) or are written off.
     * Inside the same window as a void. The last return takes whatever is left of the payment, so rounding never leaves a coin behind.
     *
     * @param  array<int, array{dispensation_item_id: string, quantity: string|int|float}>  $lines
     * @return array<string, mixed>
     */
    public function partialReturn(Dispensation $sale, array $lines, string $reason, string $disposition, ?string $refundMethod, ?string $refundReference, User $actor, array $approval = []): array
    {
        return DB::transaction(function () use ($sale, $lines, $reason, $disposition, $refundMethod, $refundReference, $actor, $approval) {
            $sale = Dispensation::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $this->assertReturnable($sale);
            $approvedBy = config('salora.pharmacy.void_requires_supervisor', false)
                ? $this->supervisors->confirm($approval['supervisor_membership_id'] ?? null, $approval['supervisor_password'] ?? null, $sale->facility_id, $actor, 'A return') : null;

            $items = DispensationItem::query()->where('dispensation_id', $sale->id)->get()->keyBy('id');
            $returned = DB::table('dispensation_return_lines')->where('organization_id', $sale->organization_id)->whereIn('dispensation_item_id', $items->keys())
                ->selectRaw('dispensation_item_id, sum(quantity) as q')->groupBy('dispensation_item_id')->pluck('q', 'dispensation_item_id');
            $grossBack = 0;
            $picked = [];
            foreach ($lines as $l) {
                $item = $items[$l['dispensation_item_id'] ?? ''] ?? throw new PharmacyException('item_not_found', 'That line is not part of this sale.', 404);
                if (isset($picked[$item->id])) {
                    throw new PharmacyException('duplicate_line', 'A line can appear once in a return.', 422);
                }
                $qty = $this->inventory->fmt($l['quantity']);
                $left = bcsub($this->inventory->fmt($item->quantity), $this->inventory->fmt($returned[$item->id] ?? 0), 3);
                if (bccomp($qty, '0', 3) <= 0 || bccomp($qty, $left, 3) > 0) {
                    throw new PharmacyException('exceeds_returnable', "Only {$left} of this line can still be returned.", 422, ['dispensation_item_id' => $item->id, 'returnable' => $left]);
                }
                $picked[$item->id] = [$item, $qty];
                $grossBack += (int) round((float) bcmul($qty, (string) ($item->unit_price_minor ?? 0), 3));
            }
            if ($picked === []) {
                throw new PharmacyException('no_lines', 'Choose at least one line to return.', 422);
            }
            $saleGross = (int) ($sale->gross_minor ?? $this->total($items->values()));
            $saleDiscount = (int) $sale->discount_minor;
            $saleVat = (int) $sale->vat_minor;
            $paid = (int) ($sale->paid_minor ?? ($saleGross - $saleDiscount + $saleVat));
            $alreadyRefunded = (int) DB::table('dispensation_returns')->where('organization_id', $sale->organization_id)->where('dispensation_id', $sale->id)->sum('refunded_minor');

            $everythingBack = $items->every(fn ($i) => bccomp(bcsub($this->inventory->fmt($i->quantity), $this->inventory->fmt(($returned[$i->id] ?? 0) + (isset($picked[$i->id]) ? $picked[$i->id][1] : 0)), 3), '0', 3) === 0);
            if ($everythingBack) {
                $refund = $paid - $alreadyRefunded;                  // the last return takes the remainder
                $grossShare = $saleGross - $this->grossReturnedSoFar($sale);
                $discountShare = $saleDiscount - $this->discountReturnedSoFar($sale);
                $vatShare = $saleVat - $this->vatReturnedSoFar($sale);
            } else {
                $grossShare = $grossBack;
                $discountShare = $saleGross > 0 ? (int) round($saleDiscount * $grossBack / $saleGross) : 0;
                $base = $saleGross - $saleDiscount;
                $vatShare = $base > 0 ? (int) round($saleVat * ($grossBack - $discountShare) / $base) : 0;
                $refund = $grossBack - $discountShare + $vatShare;
            }
            if ($refund > 0) {
                if (! in_array($refundMethod, PharmacyService::PAYMENT_METHODS, true)) {
                    throw new PharmacyException('refund_method_required', 'Say how the money was handed back: '.implode(', ', PharmacyService::PAYMENT_METHODS).'.', 422);
                }
                if ($refundMethod !== 'cash' && ($refundReference === null || trim($refundReference) === '')) {
                    throw new PharmacyException('refund_reference_required', 'Give the card terminal or transfer reference for a non-cash refund.', 422);
                }
            }

            if ($disposition === 'restock') {
                $location = StockLocation::query()->findOrFail($sale->location_id);
                foreach ($picked as [$item, $qty]) {
                    $med = Medication::query()->findOrFail($item->medication_id);
                    try {
                        $this->inventory->receive(InventoryItem::query()->findOrFail($med->inventory_item_id), $location, $qty, InventoryBatch::query()->findOrFail($item->batch_id), 'sale_return', $actor, 'dispensation', $sale->id, 'Return from '.($sale->sale_number ?? 'sale'));
                    } catch (InventoryException $e) {
                        throw new PharmacyException($e->errorCode === 'expiry_required' ? 'batch_expired' : $e->errorCode,
                            $e->errorCode === 'expiry_required' ? "{$med->generic_name} is from a batch that has expired: record the return as a write-off instead." : $e->getMessage(), 422);
                    }
                }
            }
            $id = (string) \Illuminate\Support\Str::ulid();
            $number = 'RET-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'pharmacy-return'), 6, '0', STR_PAD_LEFT);
            DB::table('dispensation_returns')->insert(['id' => $id, 'organization_id' => $sale->organization_id, 'dispensation_id' => $sale->id, 'number' => $number, 'reason' => $reason, 'disposition' => $disposition,
                'refund_method' => $refund > 0 ? $refundMethod : null, 'refund_reference' => $refund > 0 && $refundReference !== null ? trim($refundReference) : null, 'refunded_minor' => $refund,
                'returned_by' => $actor->id, 'shift_id' => $this->shifts->currentFor($sale->facility_id, $actor), 'created_at' => now()]);
            foreach ($picked as [$item, $qty]) {
                DB::table('dispensation_return_lines')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $sale->organization_id, 'return_id' => $id, 'dispensation_item_id' => $item->id, 'quantity' => $qty]);
            }
            $this->reverseInLedger($sale, $grossShare, $discountShare, $vatShare, $refund, $refundMethod, "otc.return:{$id}", "Return {$number} from {$sale->sale_number}", $actor);
            $this->audit->record('pharmacy.sale_returned', ['entity_type' => 'dispensation', 'entity_id' => $sale->id, 'facility_id' => $sale->facility_id, 'justification' => $reason,
                'changes' => ['return' => $number, 'refunded_minor' => $refund, 'disposition' => $disposition, 'approved_by' => $approvedBy]]);

            return ['id' => $id, 'number' => $number, 'refunded_minor' => $refund, 'disposition' => $disposition, 'sale' => $this->present($sale->refresh(), withItems: true)];
        });
    }

    private function assertReturnable(Dispensation $sale): void
    {
        if ($sale->type !== 'otc') {
            throw new PharmacyException('not_a_sale', 'Only over-the-counter sales can be returned here.', 422);
        }
        if (DispensationVoid::query()->where('dispensation_id', $sale->id)->exists()) {
            throw new PharmacyException('already_voided', 'This sale has been voided.', 409);
        }
        $hours = (int) config('salora.pharmacy.otc_void_window_hours', 24);
        if ($hours <= 0 || Carbon::parse($sale->created_at)->addHours($hours)->isPast()) {
            throw new PharmacyException('void_window_passed', "Goods can only be returned within {$hours} hours of the sale.", 409);
        }
    }

    private function grossReturnedSoFar(Dispensation $sale): int
    {
        return (int) DB::table('dispensation_return_lines as l')->join('dispensation_items as i', 'i.id', '=', 'l.dispensation_item_id')->join('dispensation_returns as r', 'r.id', '=', 'l.return_id')
            ->where('r.organization_id', $sale->organization_id)->where('r.dispensation_id', $sale->id)->selectRaw('coalesce(sum(round(l.quantity * i.unit_price_minor)),0) as t')->value('t');
    }

    private function discountReturnedSoFar(Dispensation $sale): int
    {
        $gross = (int) ($sale->gross_minor ?? 0);

        return $gross > 0 ? (int) round((int) $sale->discount_minor * $this->grossReturnedSoFar($sale) / $gross) : 0;
    }

    private function vatReturnedSoFar(Dispensation $sale): int
    {
        $base = (int) ($sale->gross_minor ?? 0) - (int) $sale->discount_minor;
        $back = $this->grossReturnedSoFar($sale) - $this->discountReturnedSoFar($sale);

        return $base > 0 ? (int) round((int) $sale->vat_minor * $back / $base) : 0;
    }

    /**
     * The ledger side of undoing some or all of a counter sale: revenue (and its VAT) come off, the discount share comes back, and the refund leaves the account it
     * was handed back from. A sale made before counter sales were posted has no entry to undo, so nothing is posted for it.
     */
    private function reverseInLedger(Dispensation $sale, int $gross, int $discount, int $vat, int $refund, ?string $refundMethod, string $key, string $description, User $actor): void
    {
        if (! \App\Modules\Finance\Models\JournalEntry::query()->where('idempotency_key', "otc.sale:{$sale->id}")->exists() || $refund <= 0) {
            return;
        }
        // Shares are rounded one return at a time, so the discount share is whatever balances the entry (revenue and VAT back out, the refund and the discount come in).
        $discount = $gross + $vat - $refund;
        if ($discount < 0) {
            $vat -= $discount;
            $discount = 0;
        }
        $lines = [[LedgerService::revenueAccount('pharmacy'), 'debit', $gross], [LedgerService::cashAccountFor($refundMethod ?? 'cash'), 'credit', $refund]];
        if ($vat > 0) {
            $lines[] = [LedgerService::VAT_PAYABLE, 'debit', $vat];
        }
        if ($discount > 0) {
            $lines[] = [LedgerService::DISCOUNTS, 'credit', $discount];
        }
        $this->ledger->post('otc_sale', $sale->id, $key, $description, $lines, $sale->facility_id, $actor);
    }

    /** @return array<string, mixed> the sale as a list/detail row */
    public function present(Dispensation $sale, bool $withItems = false): array
    {
        $items = DispensationItem::query()->where('dispensation_id', $sale->id)->get();
        $void = DispensationVoid::query()->where('dispensation_id', $sale->id)->first();
        $row = ['id' => $sale->id, 'sale_number' => $sale->sale_number, 'facility_id' => $sale->facility_id, 'location_id' => $sale->location_id, 'patient_id' => $sale->patient_id,
            'sold_by' => $sale->dispensed_by, 'created_at' => $sale->created_at, 'total_minor' => $sale->paid_minor !== null ? (int) $sale->paid_minor : $this->total($items),
            'payment_method' => $sale->payment_method, 'payment_reference' => $sale->payment_reference, 'status' => $void ? 'voided' : 'active',
            'gross_minor' => $sale->gross_minor !== null ? (int) $sale->gross_minor : null, 'discount_minor' => (int) $sale->discount_minor, 'vat_minor' => (int) $sale->vat_minor,
            'returned_minor' => (int) DB::table('dispensation_returns')->where('organization_id', $sale->organization_id)->where('dispensation_id', $sale->id)->sum('refunded_minor'),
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
            'items' => $row['items'], 'subtotal_minor' => $row['gross_minor'], 'discount_minor' => $row['discount_minor'], 'vat_minor' => $row['vat_minor'], 'total_minor' => $row['total_minor'], 'returned_minor' => $row['returned_minor'],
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
        $refunded = (int) $voids->sum('refunded_minor') + (int) DB::table('dispensation_returns')->where('organization_id', $this->tenant->requireId())->whereIn('dispensation_id', $sales->pluck('id'))->sum('refunded_minor');

        return ['date' => $day->toDateString(), 'sales_count' => $sales->count(), 'voided_count' => $voids->count(), 'gross_minor' => $gross, 'refunded_minor' => $refunded,
            'net_minor' => $gross - $refunded, 'discounts_minor' => (int) $active->sum('discount_minor'), 'vat_minor' => (int) $active->sum('vat_minor'), 'by_payment_method_minor' => $byMethod, 'sales_without_payment_record' => $sales->whereNull('paid_minor')->count(),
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
