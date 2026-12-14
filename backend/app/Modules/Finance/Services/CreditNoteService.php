<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceItem;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A credit note corrects an ISSUED invoice without voiding it: some lines (or part of their quantity) were billed in error or returned. It lowers what the
 * patient owes, never below zero (money already paid is refunded through a refund, not credited), and is posted to the ledger as the mirror of the lines it
 * credits: revenue and VAT payable come off, patient receivables go down, and the part of any invoice discount that belonged to those lines is handed back.
 * An invoice that has credit notes cannot be voided afterwards.
 */
class CreditNoteService
{
    public function __construct(private readonly TenantContext $tenant, private readonly LedgerService $ledger, private readonly NumberSequence $numbers, private readonly AuditLogger $audit) {}

    /** @param array<int, array{invoice_item_id: string, quantity: string|int|float}> $lines */
    public function issue(string $invoiceId, array $lines, string $reason, User $actor): array
    {
        return DB::transaction(function () use ($invoiceId, $lines, $reason, $actor) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'issued') {
                throw new FinanceException('invoice_not_creditable', 'Only an issued invoice can be credited.', 409);
            }
            $net = 0;
            $byCategory = [];
            $taxableNet = 0;
            $prepared = [];
            $seen = [];
            foreach ($lines as $l) {
                $item = InvoiceItem::query()->where('invoice_id', $invoice->id)->find($l['invoice_item_id'] ?? '') ?? throw new FinanceException('item_not_found', 'That line is not on this invoice.', 404);
                if (isset($seen[$item->id])) {
                    throw new FinanceException('duplicate_line', 'A line can appear once in a credit note.', 422);
                }
                $seen[$item->id] = true;
                $qty = $this->fmt($l['quantity']);
                $done = DB::table('credit_note_lines')->where('organization_id', $invoice->organization_id)->where('invoice_item_id', $item->id)->selectRaw('coalesce(sum(quantity),0) as q, coalesce(sum(amount_minor),0) as a')->first();
                $left = bcsub($this->fmt($item->quantity), $this->fmt($done->q), 3);
                if (bccomp($qty, '0', 3) <= 0 || bccomp($qty, $left, 3) > 0) {
                    throw new FinanceException('exceeds_creditable', "Only {$left} of '{$item->description}' can still be credited.", 422, ['invoice_item_id' => $item->id, 'creditable_quantity' => $left]);
                }
                $amount = bccomp($qty, $left, 3) === 0 ? (int) $item->line_total_minor - (int) $done->a : BillingService::lineTotal($qty, (int) $item->unit_price_minor);
                if ($amount < 1) {
                    throw new FinanceException('line_total_zero', 'This credit rounds to zero.', 422);
                }
                $net += $amount;
                $byCategory[$item->category] = ($byCategory[$item->category] ?? 0) + $amount;
                if (in_array($item->category, (array) config('salora.finance.vat_categories', []), true) && (int) $invoice->vat_minor > 0) {
                    $taxableNet += $amount;
                }
                $prepared[] = [$item, $qty, $amount];
            }
            if ($net === 0) {
                throw new FinanceException('no_lines', 'Choose at least one line to credit.', 422);
            }

            // The patient only ever owed the line less its share of any discount, so that is what comes off their bill.
            $subtotal = max(1, (int) $invoice->subtotal_minor);
            $effective = (int) bcadd(bcdiv(bcmul((string) $net, (string) ($subtotal - (int) $invoice->discount_minor), 6), (string) $subtotal, 6), '0.5', 0);
            $discountShare = $net - $effective;
            $vat = 0;
            if ((int) $invoice->vat_minor > 0 && (int) $invoice->taxable_minor > 0 && $taxableNet > 0) {
                $vatDone = (int) DB::table('credit_notes')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->id)->sum('vat_minor');
                $vat = min((int) $invoice->vat_minor - $vatDone, (int) bcadd(bcdiv(bcmul((string) $taxableNet, (string) $invoice->vat_minor, 6), (string) $invoice->taxable_minor, 6), '0.5', 0));
            }
            $amount = $effective + $vat;
            if ($amount > BillingService::balance($invoice)) {
                throw new FinanceException('exceeds_balance', 'A credit note cannot take an invoice below zero. Refund what has already been paid instead.', 422, ['balance_minor' => BillingService::balance($invoice), 'credit_minor' => $amount]);
            }

            $id = (string) Str::ulid();
            $number = 'CN-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'credit-note'), 6, '0', STR_PAD_LEFT);
            $entryLines = [];
            foreach ($byCategory as $category => $a) {
                $entryLines[] = [LedgerService::revenueAccount($category), 'debit', $a];
            }
            if ($vat > 0) {
                $entryLines[] = [LedgerService::VAT_PAYABLE, 'debit', $vat];
            }
            if ($amount > 0) {
                $entryLines[] = [LedgerService::RECEIVABLE_PATIENTS, 'credit', $amount];
            }
            if ($discountShare > 0) {
                $entryLines[] = [LedgerService::DISCOUNTS, 'credit', $discountShare];
            }
            $entry = $this->ledger->post('credit_note', $id, "credit_note:{$id}", "Credit note {$number} for {$invoice->number}", $entryLines, $invoice->facility_id, $actor);

            DB::table('credit_notes')->insert(['id' => $id, 'organization_id' => $invoice->organization_id, 'invoice_id' => $invoice->id, 'facility_id' => $invoice->facility_id, 'number' => $number,
                'net_minor' => $net, 'vat_minor' => $vat, 'amount_minor' => $amount, 'reason' => $reason, 'issued_by' => $actor->id, 'issued_at' => now(), 'journal_entry_id' => $entry->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($prepared as [$item, $qty, $a]) {
                DB::table('credit_note_lines')->insert(['id' => (string) Str::ulid(), 'organization_id' => $invoice->organization_id, 'credit_note_id' => $id, 'invoice_item_id' => $item->id, 'quantity' => $qty, 'amount_minor' => $a]);
            }
            $invoice->credited_minor = (int) $invoice->credited_minor + $amount;
            $invoice->save();
            $this->audit->record('credit_note.issued', ['entity_type' => 'credit_note', 'entity_id' => $id, 'facility_id' => $invoice->facility_id, 'justification' => $reason, 'changes' => ['number' => $number, 'amount_minor' => $amount, 'vat_minor' => $vat]]);

            return $this->present($id);
        });
    }

    /** @return array<string, mixed> */
    public function present(string $id): array
    {
        $n = DB::table('credit_notes')->where('organization_id', $this->tenant->requireId())->where('id', $id)->first();
        abort_if($n === null, 404);
        $lines = DB::table('credit_note_lines as l')->join('invoice_items as i', 'i.id', '=', 'l.invoice_item_id')->where('l.organization_id', $n->organization_id)->where('l.credit_note_id', $id)
            ->get(['l.invoice_item_id', 'i.description', 'l.quantity', 'l.amount_minor']);

        return ['id' => $n->id, 'number' => $n->number, 'invoice_id' => $n->invoice_id, 'invoice_number' => DB::table('invoices')->where('id', $n->invoice_id)->value('number'), 'facility_id' => $n->facility_id,
            'net_minor' => (int) $n->net_minor, 'vat_minor' => (int) $n->vat_minor, 'amount_minor' => (int) $n->amount_minor, 'reason' => $n->reason, 'issued_at' => $n->issued_at,
            'lines' => $lines->map(fn ($l) => ['invoice_item_id' => $l->invoice_item_id, 'description' => $l->description, 'quantity' => (string) $l->quantity, 'amount_minor' => (int) $l->amount_minor])->all()];
    }

    private function fmt(mixed $v): string
    {
        return bcadd((string) $v, '0', 3);
    }
}
