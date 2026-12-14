<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Refund;
use App\Modules\Patients\Models\Patient;
use Illuminate\Support\Facades\DB;

/**
 * The documents handed to a patient: a receipt for each payment and a receipt for each approved refund. They are built from stored records only, on every request,
 * so a reprint always shows what the books say today (including later refunds), and carry no clinical information. Layout and PDF are the client's job.
 */
class ReceiptService
{
    /** @return array<string, mixed> */
    public function forPayment(Payment $payment): array
    {
        $invoice = Invoice::query()->findOrFail($payment->invoice_id);
        $refunds = Refund::query()->where('payment_id', $payment->id)->whereIn('status', ['approved'])->orderBy('id')->get();
        $refunded = (int) $refunds->sum('amount_minor');

        return [
            'type' => 'payment_receipt',
            'number' => $payment->receipt_number,
            'issued_at' => $payment->received_at?->toIso8601String(),
            'currency' => $payment->currency,
            'seller' => $this->seller($invoice),
            'patient' => $this->patient($payment->patient_id),
            'invoice' => ['number' => $invoice->number, 'total_minor' => (int) $invoice->total_minor, 'paid_minor' => (int) $invoice->paid_minor, 'balance_minor' => max(0, (int) $invoice->total_minor - (int) $invoice->paid_minor - (int) $invoice->insurer_minor)],
            'payment' => ['amount_minor' => (int) $payment->amount_minor, 'method' => $payment->method, 'reference' => $payment->reference, 'received_by' => $this->staff($payment->received_by)],
            'refunded_minor' => $refunded,
            'net_minor' => (int) $payment->amount_minor - $refunded,
            'refunds' => $refunds->map(fn (Refund $r) => ['refund_number' => $r->refund_number, 'amount_minor' => (int) $r->amount_minor, 'approved_at' => $r->decided_at?->toIso8601String()])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function forRefund(Refund $refund): array
    {
        if ($refund->status !== 'approved') {
            throw new FinanceException('refund_not_approved', 'A refund receipt exists only for an approved refund.', 409);
        }
        $payment = Payment::query()->findOrFail($refund->payment_id);
        $invoice = Invoice::query()->findOrFail($refund->invoice_id);

        return [
            'type' => 'refund_receipt',
            'number' => $refund->refund_number,                       // null for a refund approved before numbers existed, until its payout is recorded
            'issued_at' => $refund->decided_at?->toIso8601String(),
            'currency' => $payment->currency,
            'seller' => $this->seller($invoice),
            'patient' => $this->patient($payment->patient_id),
            'invoice' => ['number' => $invoice->number],
            'original_receipt' => $payment->receipt_number,
            'refund' => ['amount_minor' => (int) $refund->amount_minor, 'reason' => $refund->reason, 'approved_by' => $this->staff($refund->decided_by), 'approved_at' => $refund->decided_at?->toIso8601String()],
            'payout' => ['status' => $refund->payout_status ?? 'pending', 'method' => $refund->payout_method, 'reference' => $refund->payout_reference, 'paid_by' => $this->staff($refund->paid_out_by), 'paid_at' => $refund->paid_out_at?->toIso8601String()],
        ];
    }

    private function seller(Invoice $invoice): array
    {
        $f = Facility::query()->find($invoice->facility_id);

        return ['organization' => DB::table('organizations')->where('id', $invoice->organization_id)->value('name'), 'facility' => $f?->name, 'address' => $f ? trim(implode(', ', array_filter([$f->address_line, $f->city, $f->state]))) : null];
    }

    private function patient(string $id): array
    {
        $p = Patient::query()->find($id);

        return ['mrn' => $p?->mrn, 'name' => $p ? trim($p->first_name.' '.$p->last_name) : null];
    }

    private function staff(?int $userId): ?string
    {
        return $userId ? User::query()->whereKey($userId)->value('name') : null;
    }
}
