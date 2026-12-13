<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\ClaimSettlement;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\PatientPolicy;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Claims move part of an invoice from the patient to an insurer. There is NO connection to any insurer or HMO: a claim is
 * submitted, adjudicated and settled by staff recording what the payer told them. The ledger follows the money:
 *   submit      patient receivable -> insurer receivable   (what we expect the insurer to pay)
 *   adjudicate  the rejected part returns to the patient receivable
 *   settle      insurer receivable -> cash/bank           (what the insurer actually paid)
 */
class InsuranceService
{
    public function __construct(
        private readonly TenantContext $tenant, private readonly LedgerService $ledger, private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
    ) {}

    public function policyIsValid(PatientPolicy $p): bool
    {
        $today = now()->startOfDay();

        return $p->is_active && ($p->valid_from === null || $p->valid_from->lte($today)) && ($p->valid_to === null || $p->valid_to->gte($today));
    }

    public function createClaim(string $invoiceId, string $policyId, int $amount, User $actor): Claim
    {
        return DB::transaction(function () use ($invoiceId, $policyId, $amount, $actor) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'issued') {
                throw new FinanceException('invoice_not_claimable', 'Only an issued invoice can be claimed.', 409);
            }
            $policy = PatientPolicy::query()->findOrFail($policyId);
            if (! \App\Modules\Finance\Models\Insurer::query()->whereKey($policy->insurer_id)->where('is_active', true)->exists()) {
                throw new FinanceException('insurer_inactive', 'This insurer is no longer active.', 422);
            }
            if ($policy->patient_id !== $invoice->patient_id) {
                throw new FinanceException('policy_patient_mismatch', 'That policy belongs to a different patient.', 422);
            }
            if (! $this->policyIsValid($policy)) {
                throw new FinanceException('policy_not_valid', 'The policy is inactive or outside its validity dates.', 422);
            }
            // Cover limit counts what is already with insurers (open claims included), so two claims cannot exceed the policy share.
            $open = (int) Claim::query()->where('invoice_id', $invoice->id)->whereIn('status', ['draft', 'submitted', 'adjudicated', 'settled'])
                ->selectRaw('coalesce(sum(case when approved_minor is null then claimed_minor else approved_minor end),0) as t')->value('t');
            $coverCap = intdiv((int) $invoice->total_minor * (int) $policy->coverage_percent, 100);
            if ($amount <= 0 || $amount + $open > $coverCap) {
                throw new FinanceException('exceeds_cover', 'The claim is more than this policy covers for the invoice.', 422, ['claimable_minor' => max(0, $coverCap - $open)]);
            }
            if ($amount > BillingService::balance($invoice)) {
                throw new FinanceException('exceeds_balance', 'The claim is more than the outstanding balance.', 422, ['balance_minor' => BillingService::balance($invoice)]);
            }
            $claim = new Claim(['facility_id' => $invoice->facility_id, 'invoice_id' => $invoice->id, 'patient_id' => $invoice->patient_id, 'policy_id' => $policy->id, 'insurer_id' => $policy->insurer_id,
                'number' => 'CLM-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'claim'), 6, '0', STR_PAD_LEFT), 'claimed_minor' => $amount, 'created_by' => $actor->id]);
            $claim->status = 'draft';
            $claim->save();
            $this->audit->record('claim.created', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id, 'changes' => ['claimed_minor' => $amount]]);

            return $claim->refresh();
        });
    }

    public function submit(string $claimId, User $actor): Claim
    {
        return DB::transaction(function () use ($claimId, $actor) {
            [$claim, $invoice] = $this->lockClaimAndInvoice($claimId);
            if ($claim->status !== 'draft') {
                throw new FinanceException('claim_not_draft', 'Only a draft claim can be submitted.', 409);
            }
            if ($invoice->status !== 'issued' || $claim->claimed_minor > BillingService::balance($invoice)) {
                throw new FinanceException('exceeds_balance', 'The invoice balance is now lower than this claim (it may have been paid or voided).', 409, ['balance_minor' => BillingService::balance($invoice)]);
            }
            if (! $this->policyIsValid(PatientPolicy::query()->findOrFail($claim->policy_id))) {
                throw new FinanceException('policy_not_valid', 'The policy is inactive or outside its validity dates.', 422);
            }
            $this->ledger->post('claim', $claim->id, "claim.submit:{$claim->id}", "Claim {$claim->number} submitted", [
                [LedgerService::RECEIVABLE_INSURERS, 'debit', (int) $claim->claimed_minor], [LedgerService::RECEIVABLE_PATIENTS, 'credit', (int) $claim->claimed_minor],
            ], $claim->facility_id, $actor);
            $invoice->insurer_minor = (int) $invoice->insurer_minor + (int) $claim->claimed_minor;
            $invoice->save();
            $claim->status = 'submitted';
            $claim->submitted_at = now();
            $claim->save();
            $this->audit->record('claim.submitted', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id]);

            return $claim->refresh();
        });
    }

    /** Record the payer's decision. The unapproved part goes back to the patient's balance. */
    public function adjudicate(string $claimId, int $approved, ?string $authorizationCode, ?string $rejectionReason, User $actor): Claim
    {
        return DB::transaction(function () use ($claimId, $approved, $authorizationCode, $rejectionReason, $actor) {
            [$claim, $invoice] = $this->lockClaimAndInvoice($claimId);
            if ($claim->status !== 'submitted') {
                throw new FinanceException('claim_not_submitted', 'Only a submitted claim can be adjudicated.', 409);
            }
            if ($approved < 0 || $approved > (int) $claim->claimed_minor) {
                throw new FinanceException('invalid_approved_amount', 'The approved amount must be between zero and the claimed amount.');
            }
            $shortfall = (int) $claim->claimed_minor - $approved;
            if ($shortfall > 0 && ($rejectionReason === null || trim($rejectionReason) === '')) {
                throw new FinanceException('rejection_reason_required', 'Say why part or all of the claim was not approved.');
            }
            if ($shortfall > 0) {
                $this->ledger->post('claim', $claim->id, "claim.adjudicate:{$claim->id}", "Claim {$claim->number} not fully approved", [
                    [LedgerService::RECEIVABLE_PATIENTS, 'debit', $shortfall], [LedgerService::RECEIVABLE_INSURERS, 'credit', $shortfall],
                ], $claim->facility_id, $actor);
                $invoice->insurer_minor = (int) $invoice->insurer_minor - $shortfall;
                $invoice->save();
            }
            $claim->approved_minor = $approved;
            $claim->authorization_code = $authorizationCode;
            $claim->rejection_reason = $shortfall > 0 ? $rejectionReason : null;
            $claim->adjudicated_at = now();
            $claim->status = $approved === 0 ? 'rejected' : 'adjudicated';
            $claim->save();
            $this->audit->record('claim.adjudicated', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id, 'changes' => ['approved_minor' => $approved, 'claimed_minor' => $claim->claimed_minor]]);

            return $claim->refresh();
        });
    }

    /** The insurer paid (all or part). Repeating the same payer reference is refused, so a re-keyed remittance cannot double-count. */
    public function settle(string $claimId, int $amount, string $reference, User $actor): Claim
    {
        return DB::transaction(function () use ($claimId, $amount, $reference, $actor) {
            $claim = Claim::query()->whereKey($claimId)->lockForUpdate()->firstOrFail();
            if (! in_array($claim->status, ['adjudicated'], true)) {
                throw new FinanceException('claim_not_payable', 'Only an approved claim can be settled.', 409);
            }
            $outstanding = (int) $claim->approved_minor - (int) $claim->settled_minor;
            if ($amount <= 0 || $amount > $outstanding) {
                throw new FinanceException('invalid_settlement_amount', 'The payment is more than the approved amount still unpaid.', 422, ['outstanding_minor' => $outstanding]);
            }
            if (ClaimSettlement::query()->where('claim_id', $claim->id)->where('reference', $reference)->exists()) {
                throw new FinanceException('duplicate_settlement', 'This remittance reference was already recorded for the claim.', 409);
            }
            $settlement = new ClaimSettlement(['claim_id' => $claim->id, 'amount_minor' => $amount, 'reference' => $reference, 'recorded_by' => $actor->id]);
            $settlement->id = (string) Str::ulid();
            $entry = $this->ledger->post('claim_settlement', $settlement->id, "claim.settle:{$settlement->id}", "Insurer payment for {$claim->number}", [
                [LedgerService::BANK, 'debit', $amount], [LedgerService::RECEIVABLE_INSURERS, 'credit', $amount],
            ], $claim->facility_id, $actor);
            $settlement->journal_entry_id = $entry->id;
            $settlement->save();
            $claim->settled_minor = (int) $claim->settled_minor + $amount;
            if ($claim->settled_minor === (int) $claim->approved_minor) {
                $claim->status = 'settled';
            }
            $claim->save();
            $this->audit->record('claim.settled', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id, 'changes' => ['amount_minor' => $amount]]);

            return $claim->refresh();
        });
    }

    /** Lock order is always invoice, then claim (the same order as voiding an invoice), so the two can never deadlock. */
    private function lockClaimAndInvoice(string $claimId): array
    {
        $invoiceId = Claim::query()->whereKey($claimId)->value('invoice_id');
        abort_if($invoiceId === null, 404);
        $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
        $claim = Claim::query()->whereKey($claimId)->lockForUpdate()->firstOrFail();

        return [$claim, $invoice];
    }

    /** The insurer will not pay the rest of an approved claim: hand the unpaid remainder back to the patient's balance. */
    public function closeShort(string $claimId, string $reason, User $actor): Claim
    {
        return DB::transaction(function () use ($claimId, $reason, $actor) {
            [$claim, $invoice] = $this->lockClaimAndInvoice($claimId);
            if ($claim->status !== 'adjudicated') {
                throw new FinanceException('claim_not_open', 'Only an approved claim that is not fully paid can be closed short.', 409);
            }
            $remainder = (int) $claim->approved_minor - (int) $claim->settled_minor;
            $this->ledger->post('claim', $claim->id, "claim.close:{$claim->id}", "Claim {$claim->number} closed short", [
                [LedgerService::RECEIVABLE_PATIENTS, 'debit', $remainder], [LedgerService::RECEIVABLE_INSURERS, 'credit', $remainder],
            ], $claim->facility_id, $actor);
            $invoice->insurer_minor = (int) $invoice->insurer_minor - $remainder;
            $invoice->save();
            $claim->rejection_reason = mb_substr(trim(($claim->rejection_reason ? $claim->rejection_reason.' | ' : '')."Closed short: $reason"), 0, 500);
            $claim->status = 'closed';
            $claim->save();
            $this->audit->record('claim.closed_short', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id, 'changes' => ['remainder_minor' => $remainder]]);

            return $claim->refresh();
        });
    }

    public function cancel(string $claimId, User $actor): Claim
    {
        return DB::transaction(function () use ($claimId, $actor) {
            [$claim] = $this->lockClaimAndInvoice($claimId);
            if ($claim->status !== 'draft') {
                throw new FinanceException('claim_not_draft', 'Only a draft claim can be cancelled; a submitted claim is decided by the insurer.', 409);
            }
            $claim->status = 'cancelled';
            $claim->save();
            $this->audit->record('claim.cancelled', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id]);

            return $claim->refresh();
        });
    }
}
