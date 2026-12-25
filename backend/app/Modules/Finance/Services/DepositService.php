<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money paid in advance. It is held as a liability (account 2200 "Patient deposits held"), not as income, until the patient's invoice is issued and the deposit is
 * applied: applying posts debit deposits held, credit patient receivables, and creates a payment (method `deposit`) on the invoice. An unused remainder can be
 * handed back, which needs the same permission as approving a refund. A payment made from a deposit cannot be refunded as a payment (the deposit is not in the till).
 */
class DepositService
{
    public const METHODS = ['cash', 'card_pos', 'bank_transfer'];

    public function __construct(private readonly TenantContext $tenant, private readonly LedgerService $ledger, private readonly NumberSequence $numbers, private readonly PaymentService $payments, private readonly AuditLogger $audit) {}

    /** @return array{0: array<string,mixed>, 1: bool} the deposit and whether this was a replay of the same request */
    public function receive(string $patientId, string $facilityId, int $amount, string $method, ?string $reference, string $idempotencyKey, User $actor): array
    {
        if (! in_array($method, self::METHODS, true)) {
            throw new FinanceException('invalid_method', 'Unsupported payment method.');
        }
        if ($amount <= 0) {
            throw new FinanceException('invalid_amount', 'The amount must be positive.');
        }
        if (! Patient::query()->where('status', 'active')->whereKey($patientId)->exists()) {
            throw new FinanceException('patient_not_found', 'Patient not found or not active.', 404);
        }
        try {
            return DB::transaction(function () use ($patientId, $facilityId, $amount, $method, $reference, $idempotencyKey, $actor) {
                $existing = DB::table('patient_deposits')->where('organization_id', $this->tenant->requireId())->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->patient_id !== $patientId || (int) $existing->amount_minor !== $amount || $existing->method !== $method) {
                        throw new FinanceException('idempotency_conflict', 'This idempotency key was already used for a different deposit.', 409);
                    }

                    return [$this->present($existing->id), true];
                }
                $id = (string) Str::ulid();
                $number = 'DEP-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'deposit'), 6, '0', STR_PAD_LEFT);
                $this->ledger->post('deposit', $id, "deposit:{$id}", "Deposit {$number}", [[LedgerService::cashAccountFor($method), 'debit', $amount], [LedgerService::DEPOSITS, 'credit', $amount]], $facilityId, $actor);
                DB::table('patient_deposits')->insert(['id' => $id, 'organization_id' => $this->tenant->requireId(), 'patient_id' => $patientId, 'facility_id' => $facilityId, 'number' => $number, 'amount_minor' => $amount,
                    'method' => $method, 'reference' => $reference, 'idempotency_key' => $idempotencyKey, 'received_by' => $actor->id, 'received_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $this->audit->record('deposit.received', ['entity_type' => 'patient_deposit', 'entity_id' => $id, 'facility_id' => $facilityId, 'changes' => ['amount_minor' => $amount, 'method' => $method, 'number' => $number]]);

                return [$this->present($id), false];
            });
        } catch (UniqueConstraintViolationException) {
            $existing = DB::table('patient_deposits')->where('organization_id', $this->tenant->requireId())->where('idempotency_key', $idempotencyKey)->first();
            if (! $existing || $existing->patient_id !== $patientId || (int) $existing->amount_minor !== $amount) {
                throw new FinanceException('idempotency_conflict', 'This idempotency key was already used for a different deposit.', 409);
            }

            return [$this->present($existing->id), true];
        }
    }

    /**
     * Money a patient paid online with a booking. It is already in the books as money held (posted when it arrived, before anyone knew which patient record it was for),
     * so this only creates the deposit it can be spent from. The caller holds the payment row lock inside a transaction.
     */
    public function adoptOnlinePayment(string $patientId, string $facilityId, int $amount, string $reference, string $paymentId, User $actor): string
    {
        $id = (string) Str::ulid();
        $number = 'DEP-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'deposit'), 6, '0', STR_PAD_LEFT);
        DB::table('patient_deposits')->insert(['id' => $id, 'organization_id' => $this->tenant->requireId(), 'patient_id' => $patientId, 'facility_id' => $facilityId, 'number' => $number, 'amount_minor' => $amount,
            'method' => 'online', 'reference' => $reference, 'idempotency_key' => "booking:{$paymentId}", 'received_by' => $actor->id, 'received_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('deposit.received', ['entity_type' => 'patient_deposit', 'entity_id' => $id, 'facility_id' => $facilityId, 'changes' => ['amount_minor' => $amount, 'method' => 'online', 'number' => $number]]);

        return $id;
    }

    /**
     * The visit an online payment was for is cancelled: empties the untouched deposit, because the money is now on the list of booking payments to return. Nothing is
     * posted here (the money is still held); returning it posts it. @return bool false when part of it was already used or handed back
     */
    public function takeBackOnlinePayment(string $depositId): bool
    {
        $taken = DB::table('patient_deposits')->where('organization_id', $this->tenant->requireId())->where('id', $depositId)->where('method', 'online')->where('applied_minor', 0)->where('refunded_minor', 0)
            ->update(['refunded_minor' => DB::raw('amount_minor'), 'updated_at' => now()]);
        $taken && $this->audit->record('deposit.moved_to_booking_refund', ['entity_type' => 'patient_deposit', 'entity_id' => $depositId]);

        return $taken === 1;
    }

    public function apply(string $depositId, string $invoiceId, int $amount, User $actor): array
    {
        return DB::transaction(function () use ($depositId, $invoiceId, $amount, $actor) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();                // lock order: invoice, then deposit
            $dep = DB::table('patient_deposits')->where('organization_id', $this->tenant->requireId())->where('id', $depositId)->lockForUpdate()->first();
            abort_if($dep === null, 404);
            if ($dep->patient_id !== $invoice->patient_id) {
                throw new FinanceException('wrong_patient', 'This deposit belongs to a different patient.', 422);
            }
            $left = (int) $dep->amount_minor - (int) $dep->applied_minor - (int) $dep->refunded_minor;
            if ($amount <= 0 || $amount > $left) {
                throw new FinanceException('exceeds_deposit', 'That is more than is left of the deposit.', 422, ['available_minor' => $left]);
            }
            $payment = $this->payments->applyDeposit($invoice, $amount, $dep->number, $actor);
            DB::table('patient_deposits')->where('id', $dep->id)->update(['applied_minor' => (int) $dep->applied_minor + $amount, 'updated_at' => now()]);
            DB::table('deposit_applications')->insert(['id' => (string) Str::ulid(), 'organization_id' => $this->tenant->requireId(), 'deposit_id' => $dep->id, 'invoice_id' => $invoice->id,
                'payment_id' => $payment->id, 'amount_minor' => $amount, 'applied_by' => $actor->id, 'created_at' => now()]);
            $this->audit->record('deposit.applied', ['entity_type' => 'patient_deposit', 'entity_id' => $dep->id, 'facility_id' => $invoice->facility_id, 'changes' => ['amount_minor' => $amount, 'invoice' => $invoice->number, 'receipt' => $payment->receipt_number]]);

            return ['deposit' => $this->present($dep->id), 'payment_id' => $payment->id, 'receipt_number' => $payment->receipt_number];
        });
    }

    /** Hand the unused part back to the patient. */
    public function refundRemainder(string $depositId, string $method, ?string $reference, User $actor): array
    {
        if (! in_array($method, self::METHODS, true)) {
            throw new FinanceException('invalid_method', 'Unsupported payment method.');
        }

        return DB::transaction(function () use ($depositId, $method, $reference, $actor) {
            $dep = DB::table('patient_deposits')->where('organization_id', $this->tenant->requireId())->where('id', $depositId)->lockForUpdate()->first();
            abort_if($dep === null, 404);
            $left = (int) $dep->amount_minor - (int) $dep->applied_minor - (int) $dep->refunded_minor;
            if ($left <= 0) {
                throw new FinanceException('nothing_to_refund', 'There is nothing left of this deposit.', 409);
            }
            $this->ledger->post('deposit_refund', $dep->id, "deposit.refund:{$dep->id}:{$dep->refunded_minor}", "Deposit {$dep->number} handed back", [[LedgerService::DEPOSITS, 'debit', $left], [LedgerService::cashAccountFor($method), 'credit', $left]], $dep->facility_id, $actor);
            DB::table('patient_deposits')->where('id', $dep->id)->update(['refunded_minor' => (int) $dep->refunded_minor + $left, 'updated_at' => now()]);
            $this->audit->record('deposit.refunded', ['entity_type' => 'patient_deposit', 'entity_id' => $dep->id, 'facility_id' => $dep->facility_id, 'changes' => ['amount_minor' => $left, 'method' => $method, 'reference' => $reference]]);

            return $this->present($dep->id);
        });
    }

    /** @return array<string, mixed> */
    public function present(string $id): array
    {
        $d = DB::table('patient_deposits')->where('organization_id', $this->tenant->requireId())->where('id', $id)->first();
        abort_if($d === null, 404);

        return ['id' => $d->id, 'number' => $d->number, 'patient_id' => $d->patient_id, 'facility_id' => $d->facility_id, 'method' => $d->method, 'reference' => $d->reference,
            'amount_minor' => (int) $d->amount_minor, 'applied_minor' => (int) $d->applied_minor, 'refunded_minor' => (int) $d->refunded_minor,
            'available_minor' => (int) $d->amount_minor - (int) $d->applied_minor - (int) $d->refunded_minor, 'received_at' => $d->received_at];
    }
}
