<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceItem;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Invoices are built from price SNAPSHOTS already taken by lab, imaging and pharmacy at the time of the order or
 * dispense, so a later catalogue price change never rewrites what a patient was quoted. A draft invoice is editable;
 * issuing it posts the ledger entry and freezes it. Corrections are a void (a reversing entry) and a rebill.
 */
class BillingService
{
    public function __construct(
        private readonly TenantContext $tenant, private readonly LedgerService $ledger,
        private readonly NumberSequence $numbers, private readonly AuditLogger $audit,
    ) {}

    public static function balance(Invoice $i): int
    {
        return max(0, (int) $i->total_minor - (int) $i->credited_minor - (int) $i->paid_minor - (int) $i->insurer_minor);
    }

    /** quantity (decimal string) x unit price, rounded half-up to whole minor units. */
    public static function lineTotal(string $quantity, int $unitPrice): int
    {
        return (int) bcadd(bcmul($quantity, (string) $unitPrice, 3), '0.5', 0);
    }

    public function create(string $facilityId, string $patientId, ?string $encounterId, User $actor): Invoice
    {
        $invoice = new Invoice(['facility_id' => $facilityId, 'patient_id' => $patientId, 'encounter_id' => $encounterId, 'currency' => config('salora.finance.currency', 'NGN'), 'created_by' => $actor->id]);
        $invoice->save();

        return $invoice->refresh();
    }

    public function lockDraft(string $id): Invoice
    {
        $invoice = Invoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        if ($invoice->status !== 'draft') {
            throw new FinanceException('invoice_not_draft', 'Only a draft invoice can be changed.', 409);
        }

        return $invoice;
    }

    /** Add a line from a billable catalogue service. */
    public function addService(string $invoiceId, string $serviceId, string $quantity): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $serviceId, $quantity) {
            $invoice = $this->lockDraft($invoiceId);
            $service = BillableService::query()->where('is_active', true)->findOrFail($serviceId);
            $price = $invoice->price_list_insurer_id ? DB::table('insurer_service_prices')->where('organization_id', $invoice->organization_id)->where('insurer_id', $invoice->price_list_insurer_id)->where('service_id', $service->id)->value('price_minor') : null;
            $this->insertItem($invoice, 'service', $service->id, null, $service->category === 'other' ? 'other' : $service->category, $service->name, $quantity, (int) ($price ?? $service->price_minor));

            return $this->retotal($invoice, true);
        });
    }

    /** Add a free-form line (reason is the description); allowed only for billing managers, audited. */
    public function addManual(string $invoiceId, string $description, string $category, string $quantity, int $unitPrice, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $description, $category, $quantity, $unitPrice, $actor) {
            $invoice = $this->lockDraft($invoiceId);
            $item = $this->insertItem($invoice, 'manual', null, null, $category, $description, $quantity, $unitPrice);
            $this->audit->record('invoice.manual_line_added', ['entity_type' => 'invoice', 'entity_id' => $invoice->id, 'facility_id' => $invoice->facility_id, 'changes' => ['item' => $item->id, 'total_minor' => $item->line_total_minor]]);

            return $this->retotal($invoice, true);
        });
    }

    /** Bill something another module already priced: lab test, imaging study, dispensed medicine. */
    public function addCharge(string $invoiceId, string $sourceType, string $sourceId): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $sourceType, $sourceId) {
            $invoice = $this->lockDraft($invoiceId);
            [$category, $description, $quantity, $unit] = $this->resolveSource($invoice, $sourceType, $sourceId);
            $this->insertItem($invoice, $sourceType, $sourceId, "$sourceType:$sourceId", $category, $description, $quantity, $unit);

            return $this->retotal($invoice, true);
        });
    }

    /**
     * Put the bed-days a patient has accrued (and that are not already on a live invoice) onto a draft invoice: one line per ward and rate, e.g.
     * "Bed days - Male Medical (3 days)". The invoice must be for the same patient and facility as the admission.
     */
    public function addBedDays(string $invoiceId, string $admissionId): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $admissionId) {
            $invoice = $this->lockDraft($invoiceId);
            $admission = \App\Modules\Operations\Models\Admission::query()->findOrFail($admissionId);
            if ($admission->patient_id !== $invoice->patient_id || $admission->facility_id !== $invoice->facility_id) {
                throw new FinanceException('source_not_found', 'That admission was not found for this patient at this facility.', 404);
            }
            $beds = app(\App\Modules\Operations\Services\BedDayService::class);
            $beds->accrue($admission);
            $charges = $beds->unbilled($admission);
            if ($charges->isEmpty()) {
                throw new FinanceException('nothing_to_bill', 'There are no unbilled bed-days for this admission (or the ward has no daily rate).', 409);
            }
            foreach ($charges->groupBy(fn ($c) => $c->ward_id.'|'.$c->rate_minor) as $group) {
                $first = $group->first();
                $ward = \App\Modules\Operations\Models\Ward::query()->find($first->ward_id);
                $days = $group->count();
                $item = $this->insertItem($invoice, 'bed_days', $admission->id, 'bed_days:'.$first->id, 'bed',
                    'Bed days - '.($ward?->name ?? 'ward').' ('.$days.' '.($days === 1 ? 'day' : 'days').', '.$first->charge_date->toDateString().($days > 1 ? ' to '.$group->last()->charge_date->toDateString() : '').')',
                    (string) $days, (int) $first->rate_minor);
                \App\Modules\Operations\Models\BedDayCharge::query()->whereIn('id', $group->pluck('id'))->update(['invoice_item_id' => $item->id]);
            }

            return $this->retotal($invoice, true);
        });
    }

    /** Recompute an invoice's totals from its lines (used after re-pricing). A discount stays unless it now exceeds the subtotal. */
    public function recalculate(string $invoiceId): Invoice
    {
        return DB::transaction(fn () => $this->retotal(Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail(), false));
    }

    public function removeItem(string $invoiceId, string $itemId): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $itemId) {
            $invoice = $this->lockDraft($invoiceId);
            InvoiceItem::query()->where('invoice_id', $invoice->id)->findOrFail($itemId)->delete();

            return $this->retotal($invoice, true);
        });
    }

    public function setDiscount(string $invoiceId, int $amount, ?string $reason, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $amount, $reason, $actor) {
            $invoice = $this->lockDraft($invoiceId);
            $subtotal = (int) InvoiceItem::query()->where('invoice_id', $invoice->id)->sum('line_total_minor');
            if ($amount > 0 && ($reason === null || mb_strlen(trim($reason)) < 10)) {
                throw new FinanceException('discount_reason_required', 'A discount needs a written reason (at least 10 characters).');
            }
            if ($amount > $subtotal) {
                throw new FinanceException('discount_too_large', 'A discount cannot exceed the invoice subtotal.');
            }
            $this->assertDiscountAllowed($amount, $subtotal, $actor);
            $invoice->discount_minor = $amount;
            $invoice->discount_reason = $amount > 0 ? trim($reason) : null;
            $this->audit->record('invoice.discount_set', ['entity_type' => 'invoice', 'entity_id' => $invoice->id, 'facility_id' => $invoice->facility_id, 'changes' => ['discount_minor' => $amount, 'subtotal_minor' => $subtotal]]);

            return $this->retotal($invoice);
        });
    }

    private function assertDiscountAllowed(int $amount, int $subtotal, User $actor): void
    {
        $limit = (int) config('salora.finance.discount_approval_percent', 10);
        if ($amount * 100 > $subtotal * $limit && ! Gate::forUser($actor)->allows('refunds.approve')) {
            throw new FinanceException('discount_needs_approval', "Discounts above {$limit}% need someone who can approve refunds and write-offs.", 403);
        }
    }

    public function issue(string $invoiceId, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $actor) {
            $invoice = $this->lockDraft($invoiceId);
            $this->retotal($invoice);
            // The issuer must be allowed to apply whatever discount is on the invoice now (it may have been set by someone else).
            $this->assertDiscountAllowed((int) $invoice->discount_minor, (int) $invoice->subtotal_minor, $actor);
            if ($invoice->total_minor <= 0) {
                throw new FinanceException('invoice_empty', 'An invoice needs at least one charged line and a positive total.');
            }
            $invoice->number = 'INV-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'invoice'), 6, '0', STR_PAD_LEFT);
            $invoice->status = 'issued';
            $invoice->issued_by = $actor->id;
            $invoice->issued_at = now();
            $invoice->save();

            $byCategory = InvoiceItem::query()->where('invoice_id', $invoice->id)->get()
                ->groupBy(fn ($i) => LedgerService::revenueAccount($i->category))->map(fn ($g) => (int) $g->sum('line_total_minor'));
            $lines = [[LedgerService::RECEIVABLE_PATIENTS, 'debit', (int) $invoice->total_minor]];
            if ($invoice->discount_minor > 0) {
                $lines[] = [LedgerService::DISCOUNTS, 'debit', (int) $invoice->discount_minor];
            }
            foreach ($byCategory as $code => $amount) {
                $lines[] = [$code, 'credit', $amount];
            }
            if ($invoice->vat_minor > 0) {
                $lines[] = [LedgerService::VAT_PAYABLE, 'credit', (int) $invoice->vat_minor];
            }
            $this->ledger->post('invoice', $invoice->id, "invoice.issue:{$invoice->id}", "Invoice {$invoice->number}", $lines, $invoice->facility_id, $actor);
            $this->audit->record('invoice.issued', ['entity_type' => 'invoice', 'entity_id' => $invoice->id, 'facility_id' => $invoice->facility_id, 'changes' => ['number' => $invoice->number, 'total_minor' => $invoice->total_minor]]);

            return $invoice->refresh();
        });
    }

    public function void(string $invoiceId, string $reason, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $reason, $actor) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            if ($invoice->status === 'void') {
                throw new FinanceException('invoice_void', 'This invoice is already void.', 409);
            }
            if ($invoice->status === 'issued') {
                if ($invoice->paid_minor > 0) {
                    throw new FinanceException('invoice_has_payments', 'Refund the payments before voiding this invoice.', 409);
                }
                if ((int) $invoice->credited_minor > 0) {
                    throw new FinanceException('invoice_has_credit_notes', 'This invoice has credit notes. Void is not possible; raise further credit notes or refund.', 409);
                }
                if ($invoice->insurer_minor > 0 || DB::table('claims')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->id)->whereIn('status', ['submitted', 'adjudicated', 'settled'])->exists()) {
                    throw new FinanceException('invoice_has_claims', 'Cancel or settle the insurance claims before voiding this invoice.', 409);
                }
                if (DB::table('payment_intents')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->id)->whereIn('status', ['pending', 'needs_review'])->exists()) {
                    throw new FinanceException('invoice_has_pending_payment', 'A payment is in progress or waiting for review on this invoice. Cancel or resolve it first.', 409);
                }
                $entry = JournalEntry::query()->where('idempotency_key', "invoice.issue:{$invoice->id}")->firstOrFail();
                $this->ledger->reverse($entry, "invoice.void:{$invoice->id}", "Void invoice {$invoice->number}", $actor);
            }
            // Free the billed items so the work can be billed again on a corrected invoice.
            InvoiceItem::query()->where('invoice_id', $invoice->id)->update(['source_key' => null]);
            DB::table('claims')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->id)->where('status', 'draft')->update(['status' => 'cancelled']);
            $invoice->status = 'void';
            $invoice->voided_by = $actor->id;
            $invoice->voided_at = now();
            $invoice->void_reason = $reason;
            $invoice->save();
            $this->audit->record('invoice.voided', ['entity_type' => 'invoice', 'entity_id' => $invoice->id, 'facility_id' => $invoice->facility_id, 'changes' => ['reason' => $reason]]);

            return $invoice->refresh();
        });
    }

    // ---------------------------------------------------------------- internals

    private function insertItem(Invoice $invoice, string $type, ?string $sourceId, ?string $key, string $category, string $description, string $quantity, int $unit): InvoiceItem
    {
        if (! preg_match('/^\d{1,11}(\.\d{1,3})?$/', $quantity) || bccomp($quantity, '0', 3) <= 0) {
            throw new FinanceException('invalid_quantity', 'Quantity must be a positive number with at most 3 decimals.');
        }
        if ($unit <= 0) {
            throw new FinanceException('no_price', 'This item has no price, so it cannot be billed. Set a price first.');
        }
        if ($key !== null && InvoiceItem::query()->where('source_key', $key)->exists()) {
            throw new FinanceException('already_billed', 'This item is already on an invoice.', 409);
        }

        $exact = bcmul($quantity, (string) $unit, 3);
        if (bccomp($exact, '100000000000', 0) > 0) {
            throw new FinanceException('line_too_large', 'This line is larger than the system allows.');
        }
        $total = self::lineTotal($quantity, $unit);
        if ($total < 1) {
            throw new FinanceException('line_total_zero', 'This line rounds to zero. Use a larger quantity or price.');
        }

        try {
            return InvoiceItem::query()->create([
                'invoice_id' => $invoice->id, 'source_type' => $type, 'source_id' => $sourceId, 'source_key' => $key, 'category' => $category,
                'description' => mb_substr($description, 0, 255), 'quantity' => $quantity, 'unit_price_minor' => $unit, 'line_total_minor' => $total,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw new FinanceException('already_billed', 'This item is already on an invoice.', 409);
        }
    }

    /**
     * VAT on an invoice: the lines in the configured VAT categories, reduced pro rata by any discount, times the rate. Rate 0 (the default) means no VAT.
     *
     * @return array{0: int, 1: int, 2: float} taxable lines before discount, VAT, rate
     */
    private function vat(Invoice $invoice, int $subtotal): array
    {
        $rate = (float) config('salora.finance.vat_percent', 0);
        $categories = (array) config('salora.finance.vat_categories', []);
        if ($rate <= 0 || $categories === [] || $subtotal <= 0) {
            return [0, 0, 0.0];
        }
        $taxable = (int) InvoiceItem::query()->where('invoice_id', $invoice->id)->whereIn('category', $categories)->sum('line_total_minor');
        $afterDiscount = bcdiv(bcmul((string) $taxable, (string) ($subtotal - (int) $invoice->discount_minor), 6), (string) $subtotal, 6);

        return [$taxable, (int) bcadd(bcdiv(bcmul($afterDiscount, (string) $rate, 6), '100', 6), '0.5', 0), $rate];
    }

    /** $itemsChanged: a discount was agreed for a particular subtotal, so changing the lines voids it (it must be set again and re-approved). */
    private function retotal(Invoice $invoice, bool $itemsChanged = false): Invoice
    {
        $subtotal = (int) InvoiceItem::query()->where('invoice_id', $invoice->id)->sum('line_total_minor');
        if ($itemsChanged || $invoice->discount_minor > $subtotal) {
            $invoice->discount_minor = 0;                            // items were removed: a stale discount must not exceed the new subtotal
            $invoice->discount_reason = null;
        }
        $invoice->subtotal_minor = $subtotal;
        [$taxable, $vat, $rate] = $this->vat($invoice, $subtotal);
        $invoice->taxable_minor = $taxable;
        $invoice->vat_minor = $vat;
        $invoice->vat_rate_percent = $rate;
        $invoice->total_minor = $subtotal - (int) $invoice->discount_minor + $vat;
        $invoice->save();

        return $invoice->refresh();
    }

    /** @return array{0:string,1:string,2:string,3:int} category, description, quantity, unit price */
    private function resolveSource(Invoice $invoice, string $type, string $id): array
    {
        $org = $invoice->organization_id;
        if ($type === 'dispensation_item' && DB::table('dispensation_items as i')->join('dispensations as d', 'd.id', '=', 'i.dispensation_id')->where('i.organization_id', $org)->where('i.id', $id)
            ->where('d.type', 'otc')->where('d.paid_minor', '>', 0)->exists()) {
            // A counter sale is paid and in the books when it is made; putting it on an invoice as well would charge the customer, and count the income, twice.
            throw new FinanceException('already_paid_at_counter', 'This counter sale was paid for at the till. It cannot also be billed on an invoice.', 409);
        }
        $row = match ($type) {
            'lab_request_item' => DB::table('lab_request_items as i')->join('lab_requests as r', 'r.id', '=', 'i.request_id')
                ->where('i.organization_id', $org)->where('i.id', $id)->where('r.patient_id', $invoice->patient_id)->where('r.facility_id', $invoice->facility_id)->where('i.status', '<>', 'cancelled')
                ->first(['i.test_name as d', 'i.price_minor as p']),
            'imaging_request' => DB::table('imaging_requests as r')->where('r.organization_id', $org)->where('r.id', $id)
                ->where('r.patient_id', $invoice->patient_id)->where('r.facility_id', $invoice->facility_id)->where('r.status', '<>', 'cancelled')
                ->first(['r.service_name as d', 'r.price_minor as p']),
            'dispensation_item' => DB::table('dispensation_items as i')->join('dispensations as d', 'd.id', '=', 'i.dispensation_id')->join('medications as m', 'm.id', '=', 'i.medication_id')
                ->where('i.organization_id', $org)->where('i.id', $id)->where('d.patient_id', $invoice->patient_id)->where('d.facility_id', $invoice->facility_id)
                ->first(['m.generic_name as d', 'm.strength as s', 'i.quantity as q', 'i.unit_price_minor as p']),
            default => throw new FinanceException('unknown_source', 'Unknown billable source.'),
        };
        if (! $row) {
            // Same patient and facility only. Anything else looks like it does not exist.
            throw new FinanceException('source_not_found', 'That item was not found for this patient at this facility, or it was cancelled.', 404);
        }
        if ($row->p === null || (int) $row->p <= 0) {
            throw new FinanceException('no_price', 'This item has no price, so it cannot be billed.');
        }

        return match ($type) {
            'lab_request_item' => ['lab', $row->d, '1.000', (int) $row->p],
            'imaging_request' => ['imaging', $row->d, '1.000', (int) $row->p],
            'dispensation_item' => ['pharmacy', trim($row->d.' '.$row->s), (string) $row->q, (int) $row->p],
        };
    }
}
