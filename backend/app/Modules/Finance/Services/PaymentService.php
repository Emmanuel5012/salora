<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Contracts\PaymentGateway;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentIntent;
use App\Modules\Finance\Models\Refund;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentService
{
    public const METHODS = ['cash', 'card_pos', 'bank_transfer'];

    public function __construct(
        private readonly TenantContext $tenant, private readonly LedgerService $ledger, private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
    ) {}

    public function gateway(string $name): PaymentGateway
    {
        $class = config("salora.finance.gateways.$name");
        if (! $class || config('salora.finance.gateway') !== $name) {
            throw new FinanceException('gateway_not_configured', 'This payment gateway is not enabled.', 404);
        }

        return app($class);
    }

    /**
     * Record money received at the counter. $idempotencyKey makes a retried request (flaky network, double click)
     * return the original receipt instead of charging the invoice twice.
     *
     * @return array{0: Payment, 1: bool} payment and whether it was a replay
     */
    public function record(string $invoiceId, string $method, int $amount, ?string $reference, string $idempotencyKey, ?User $actor): array
    {
        if (! in_array($method, self::METHODS, true)) {
            throw new FinanceException('invalid_method', 'Unsupported payment method.');
        }
        try {
            return DB::transaction(function () use ($invoiceId, $method, $amount, $reference, $idempotencyKey, $actor) {
                $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                if ($existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first()) {
                    if ($existing->invoice_id !== $invoice->id || $existing->amount_minor !== $amount || $existing->method !== $method) {
                        throw new FinanceException('idempotency_conflict', 'This idempotency key was already used for a different payment.', 409);
                    }

                    return [$existing, true];
                }

                return [$this->apply($invoice, $method, $amount, $reference, $idempotencyKey, null, $actor), false];
            });
        } catch (UniqueConstraintViolationException) {
            // Two identical requests raced past the lookup; the loser reads the winner's receipt.
            $existing = Payment::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
            if ($existing->invoice_id !== $invoiceId || $existing->amount_minor !== $amount || $existing->method !== $method) {
                throw new FinanceException('idempotency_conflict', 'This idempotency key was already used for a different payment.', 409);
            }

            return [$existing, true];
        }
    }

    /** A payment funded from a patient deposit. The caller (DepositService) holds the invoice lock inside a transaction and has checked the deposit. */
    public function applyDeposit(Invoice $invoice, int $amount, string $depositNumber, User $actor): Payment
    {
        return $this->apply($invoice, 'deposit', $amount, $depositNumber, null, null, $actor);
    }

    /** Create the payment row and ledger entry. Caller holds the invoice row lock inside a transaction. */
    private function apply(Invoice $invoice, string $method, int $amount, ?string $reference, ?string $idempotencyKey, ?PaymentIntent $intent, ?User $actor): Payment
    {
        if ($invoice->status !== 'issued') {
            throw new FinanceException('invoice_not_payable', 'Only an issued invoice can be paid.', 409);
        }
        if ($amount <= 0) {
            throw new FinanceException('invalid_amount', 'Amount must be positive.');
        }
        if ($amount > BillingService::balance($invoice)) {
            throw new FinanceException('overpayment', 'The amount is more than the outstanding balance.', 422, ['balance_minor' => BillingService::balance($invoice)]);
        }
        $payment = Payment::query()->create([
            'facility_id' => $invoice->facility_id, 'invoice_id' => $invoice->id, 'patient_id' => $invoice->patient_id,
            'receipt_number' => 'RCT-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'receipt'), 6, '0', STR_PAD_LEFT),
            'method' => $method, 'amount_minor' => $amount, 'currency' => $invoice->currency, 'reference' => $reference, 'idempotency_key' => $idempotencyKey,
            'intent_id' => $intent?->id, 'received_by' => $actor?->id,
        ]);
        $entry = $this->ledger->post('payment', $payment->id, "payment:{$payment->id}", "Payment {$payment->receipt_number} for {$invoice->number}", [
            [LedgerService::cashAccountFor($method), 'debit', $amount], [LedgerService::RECEIVABLE_PATIENTS, 'credit', $amount],
        ], $invoice->facility_id, $actor);
        $invoice->paid_minor = (int) $invoice->paid_minor + $amount;
        $invoice->save();
        $this->audit->record('payment.received', ['entity_type' => 'payment', 'entity_id' => $payment->id, 'facility_id' => $invoice->facility_id, 'changes' => ['amount_minor' => $amount, 'method' => $method, 'receipt' => $payment->receipt_number, 'entry' => $entry->id]]);

        return $payment->refresh();
    }

    // ---------------------------------------------------------------- online payments

    public function createIntent(string $invoiceId, int $amount, string $gatewayName, User $actor): PaymentIntent
    {
        $gateway = $this->gateway($gatewayName);

        return DB::transaction(function () use ($invoiceId, $amount, $gateway, $actor) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'issued') {
                throw new FinanceException('invoice_not_payable', 'Only an issued invoice can be paid.', 409);
            }
            if ($amount <= 0 || $amount > BillingService::balance($invoice)) {
                throw new FinanceException('invalid_amount', 'Amount must be positive and not more than the outstanding balance.', 422, ['balance_minor' => BillingService::balance($invoice)]);
            }
            $reference = 'SAL-'.Str::upper(Str::random(20));
            $init = $gateway->initialize($reference, $amount, $invoice->currency, (string) $invoice->number);
            $intent = new PaymentIntent(['invoice_id' => $invoice->id, 'gateway' => $gateway->name(), 'reference' => $reference, 'amount_minor' => $amount, 'currency' => $invoice->currency, 'checkout_url' => $init['checkout_url'] ?? null, 'created_by' => $actor->id]);
            $intent->status = 'pending';
            $intent->save();

            return $intent->refresh();
        });
    }

    /**
     * Gateway callback. Idempotent: replays of the same event (or a later, contradicting one) never create a second payment.
     * Returns a short outcome string for the HTTP layer and for tests.
     */
    public function handleWebhook(string $gatewayName, string $rawBody, array $headers): string
    {
        $event = $this->gateway($gatewayName)->parseWebhook($rawBody, $headers);   // authenticity first, before touching any data

        $found = PaymentIntent::withoutGlobalScopes()->where('reference', $event->reference)->where('gateway', $gatewayName)->first();
        if (! $found) {
            return 'ignored';                                                       // unknown reference: say nothing about what exists
        }

        return $this->tenant->runAs($found->organization_id, fn () => DB::transaction(function () use ($found, $event) {
            $intent = PaymentIntent::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            if ($intent->status === 'failed' && $event->status === 'success') {
                // Out-of-order or retried events: the provider now says it IS paid after saying it failed (or after we cancelled).
                $intent->gateway_event_id = $event->eventId;

                return $this->review($intent, 'success_after_failure');
            }
            if ($intent->status !== 'pending') {
                if ($intent->status === 'succeeded' && $event->status === 'failed') {
                    $this->audit->record('payment.callback_conflict', ['entity_type' => 'payment_intent', 'entity_id' => $intent->id, 'changes' => ['event' => $event->eventId]]);
                }

                return 'duplicate';
            }
            $intent->gateway_event_id = $event->eventId;
            if ($event->status === 'failed') {
                $intent->status = 'failed';
                $intent->completed_at = now();
                $intent->save();

                return 'failed';
            }
            $invoice = Invoice::query()->whereKey($intent->invoice_id)->lockForUpdate()->firstOrFail();
            // Money has arrived but cannot be applied automatically: park it for a human instead of guessing.
            if ($event->amountMinor !== (int) $intent->amount_minor || $event->currency !== $intent->currency) {
                return $this->review($intent, 'amount_or_currency_mismatch');
            }
            if ($invoice->status !== 'issued' || $intent->amount_minor > BillingService::balance($invoice)) {
                return $this->review($intent, 'invoice_changed');
            }
            $this->apply($invoice, 'gateway', (int) $intent->amount_minor, $intent->reference, null, $intent, null);
            $intent->status = 'succeeded';
            $intent->completed_at = now();
            $intent->save();

            return 'paid';
        }));
    }

    /** Abandon a checkout that was never completed. A late success callback for it is parked for review, not applied. */
    public function cancelIntent(string $intentId, User $actor): PaymentIntent
    {
        return DB::transaction(function () use ($intentId, $actor) {
            $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->firstOrFail();
            if ($intent->status !== 'pending') {
                throw new FinanceException('intent_not_pending', 'Only a pending payment attempt can be cancelled.', 409);
            }
            $intent->status = 'failed';
            $intent->note = 'cancelled_by_staff';
            $intent->completed_at = now();
            $intent->save();
            $this->audit->record('payment.intent_cancelled', ['entity_type' => 'payment_intent', 'entity_id' => $intent->id, 'changes' => ['by' => $actor->id]]);

            return $intent->refresh();
        });
    }

    /**
     * A person settles a payment the system could not apply. 'apply' records it against the invoice if it still fits;
     * 'dismiss' means the money was returned to the payer outside this system (the note says how).
     */
    public function resolveIntent(string $intentId, string $action, string $note, User $actor): PaymentIntent
    {
        return DB::transaction(function () use ($intentId, $action, $note, $actor) {
            $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->firstOrFail();
            if ($intent->status !== 'needs_review') {
                throw new FinanceException('intent_not_in_review', 'This payment attempt is not waiting for review.', 409);
            }
            if ($action === 'apply') {
                $invoice = Invoice::query()->whereKey($intent->invoice_id)->lockForUpdate()->firstOrFail();
                $this->apply($invoice, 'gateway', (int) $intent->amount_minor, $intent->reference, null, $intent, $actor);
                $intent->status = 'succeeded';
            } else {
                $intent->status = 'failed';
            }
            $intent->note = mb_substr("resolved:{$action}: {$note}", 0, 300);
            $intent->save();
            $this->audit->record('payment.intent_resolved', ['entity_type' => 'payment_intent', 'entity_id' => $intent->id, 'changes' => ['action' => $action]]);

            return $intent->refresh();
        });
    }

    private function review(PaymentIntent $intent, string $why): string
    {
        $intent->status = 'needs_review';
        $intent->note = $why;
        $intent->completed_at = now();
        $intent->save();
        $this->audit->record('payment.needs_review', ['entity_type' => 'payment_intent', 'entity_id' => $intent->id, 'changes' => ['why' => $why]]);

        return 'needs_review';
    }

    // ---------------------------------------------------------------- refunds

    public function requestRefund(string $paymentId, int $amount, string $reason, User $actor): Refund
    {
        return DB::transaction(function () use ($paymentId, $amount, $reason, $actor) {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if ($payment->method === 'deposit') {
                throw new FinanceException('deposit_payment_not_refundable', 'This payment came from a deposit, which is not in the till. Credit the invoice instead.', 409);
            }
            $open = (int) Refund::query()->where('payment_id', $payment->id)->whereIn('status', ['requested', 'approved'])->sum('amount_minor');
            if ($amount <= 0 || $amount > (int) $payment->amount_minor - $open) {
                throw new FinanceException('invalid_refund_amount', 'The refund is more than what is left of this payment.', 422, ['refundable_minor' => (int) $payment->amount_minor - $open]);
            }
            $refund = new Refund(['payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id, 'amount_minor' => $amount, 'reason' => $reason, 'requested_by' => $actor->id]);
            $refund->status = 'requested';
            $refund->save();
            $this->audit->record('refund.requested', ['entity_type' => 'refund', 'entity_id' => $refund->id, 'facility_id' => $payment->facility_id, 'changes' => ['amount_minor' => $amount]]);

            return $refund->refresh();
        });
    }

    /** Someone other than the requester decides. An approved refund posts to the ledger and lowers the invoice's paid amount. */
    public function decideRefund(string $refundId, bool $approve, ?string $note, User $actor): Refund
    {
        return DB::transaction(function () use ($refundId, $approve, $note, $actor) {
            $refund = Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();
            if ($refund->status !== 'requested') {
                throw new FinanceException('refund_decided', 'This refund was already decided.', 409);
            }
            if ($refund->requested_by === $actor->id) {
                throw new FinanceException('self_approval', 'A refund must be decided by someone other than the person who requested it.', 403);
            }
            $refund->decided_by = $actor->id;
            $refund->decided_at = now();
            $refund->decision_note = $note;
            if (! $approve) {
                $refund->status = 'rejected';
                $refund->save();
                $this->audit->record('refund.rejected', ['entity_type' => 'refund', 'entity_id' => $refund->id]);

                return $refund->refresh();
            }
            $invoice = Invoice::query()->whereKey($refund->invoice_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->findOrFail($refund->payment_id);
            if ((int) $invoice->paid_minor < (int) $refund->amount_minor) {
                throw new FinanceException('refund_exceeds_paid', 'The invoice has less paid than this refund.', 409);
            }
            $entry = $this->ledger->post('refund', $refund->id, "refund:{$refund->id}", "Refund of {$payment->receipt_number}", [
                [LedgerService::RECEIVABLE_PATIENTS, 'debit', (int) $refund->amount_minor], [LedgerService::cashAccountFor($payment->method), 'credit', (int) $refund->amount_minor],
            ], $invoice->facility_id, $actor);
            $invoice->paid_minor = (int) $invoice->paid_minor - (int) $refund->amount_minor;
            $invoice->save();
            $refund->status = 'approved';
            $refund->journal_entry_id = $entry->id;
            $refund->refund_number = $this->refundNumber();
            $refund->payout_status = 'pending';
            $refund->save();
            // The books are settled now. Returning the money happens outside this system (cash back, bank transfer, provider dashboard):
            // nothing is initiated here, and the person who hands it over records it with recordPayout().
            $this->audit->record('refund.approved', ['entity_type' => 'refund', 'entity_id' => $refund->id, 'facility_id' => $invoice->facility_id, 'changes' => ['amount_minor' => $refund->amount_minor]]);

            return $refund->refresh();
        });
    }

    public const PAYOUT_METHODS = ['cash', 'card_pos', 'bank_transfer', 'provider_dashboard'];

    private function refundNumber(): string
    {
        return 'RFD-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'refund'), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Records that an approved refund has been paid back to the patient. It does not move money and does not touch the ledger (approval already did):
     * it is the operational record and the audit trail of who handed it over. Once only.
     */
    public function recordPayout(string $refundId, string $method, ?string $reference, User $actor): Refund
    {
        if (! in_array($method, self::PAYOUT_METHODS, true)) {
            throw new FinanceException('invalid_method', 'Unsupported payout method.');
        }
        if ($method !== 'cash' && ($reference === null || trim($reference) === '')) {
            throw new FinanceException('reference_required', 'Give the transfer, terminal or provider reference for a payout that is not cash.', 422);
        }

        return DB::transaction(function () use ($refundId, $method, $reference, $actor) {
            $refund = Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();
            if ($refund->status !== 'approved') {
                throw new FinanceException('refund_not_approved', 'Only an approved refund can be paid out.', 409);
            }
            if ($refund->payout_status === 'paid') {
                throw new FinanceException('payout_recorded', 'This refund was already paid out.', 409);
            }
            // Refunds approved before numbers existed get theirs now, so every payout has a document.
            $refund->refund_number ??= $this->refundNumber();
            $refund->payout_status = 'paid';
            $refund->payout_method = $method;
            $refund->payout_reference = $reference !== null ? trim($reference) : null;
            $refund->paid_out_by = $actor->id;
            $refund->paid_out_at = now();
            $refund->save();
            $this->audit->record('refund.paid_out', ['entity_type' => 'refund', 'entity_id' => $refund->id, 'facility_id' => Invoice::query()->whereKey($refund->invoice_id)->value('facility_id'), 'changes' => ['method' => $method, 'reference' => $refund->payout_reference, 'refund_number' => $refund->refund_number]]);

            return $refund->refresh();
        });
    }
}
