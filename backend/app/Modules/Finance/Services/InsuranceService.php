<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\ClaimSettlement;
use App\Modules\Finance\Models\Insurer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\PreAuthorization;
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

    /**
     * @param  ?string  $preAuthId  a pre-authorization to draw this claim on (required when the insurer demands one)
     * @param  ?Claim  $resubmits  the rejected claim this one tries again
     */
    public function createClaim(string $invoiceId, string $policyId, int $amount, User $actor, ?string $preAuthId = null, ?Claim $resubmits = null, ?string $note = null): Claim
    {
        return DB::transaction(function () use ($invoiceId, $policyId, $amount, $actor, $preAuthId, $resubmits, $note) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'issued') {
                throw new FinanceException('invoice_not_claimable', 'Only an issued invoice can be claimed.', 409);
            }
            $policy = PatientPolicy::query()->findOrFail($policyId);
            $insurer = Insurer::query()->where('is_active', true)->find($policy->insurer_id);
            if (! $insurer) {
                throw new FinanceException('insurer_inactive', 'This insurer is no longer active.', 422);
            }
            $this->assertWithinFilingDeadline($insurer, $invoice);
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
            $preAuth = null;
            if ($preAuthId !== null) {
                $preAuth = PreAuthorization::query()->lockForUpdate()->find($preAuthId) ?? throw new FinanceException('preauth_not_found', 'That pre-authorization does not exist.', 404);
                if ($preAuth->patient_id !== $invoice->patient_id) {
                    throw new FinanceException('preauth_policy_mismatch', 'That pre-authorization belongs to a different patient.', 422);
                }
                app(PreAuthorizationService::class)->assertUsable($preAuth, $policy->id, $amount);
            } elseif ($insurer->requires_preauth) {
                throw new FinanceException('preauth_required', "{$insurer->name} requires an approved pre-authorization before a claim.", 422);
            }
            $claim = new Claim(['facility_id' => $invoice->facility_id, 'invoice_id' => $invoice->id, 'patient_id' => $invoice->patient_id, 'policy_id' => $policy->id, 'insurer_id' => $policy->insurer_id,
                'pre_authorization_id' => $preAuth?->id, 'resubmission_of' => $resubmits?->id, 'resubmission_note' => $note, 'resubmission_count' => $resubmits ? (int) $resubmits->resubmission_count + 1 : 0,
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
            $this->assertWithinFilingDeadline(Insurer::query()->findOrFail($claim->insurer_id), $invoice);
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

    /** An insurer that sets a filing limit will not pay a claim filed more than that many days after the invoice was issued. */
    private function assertWithinFilingDeadline(Insurer $insurer, Invoice $invoice): void
    {
        if ($insurer->filing_days === null || $invoice->issued_at === null) {
            return;
        }
        $deadline = $invoice->issued_at->copy()->addDays((int) $insurer->filing_days);
        if ($deadline->isPast()) {
            throw new FinanceException('filing_deadline_passed', "{$insurer->name} accepts claims within {$insurer->filing_days} days of the invoice; that ended on {$deadline->toDateString()}.", 422, ['deadline' => $deadline->toDateString()]);
        }
    }

    /**
     * Try a rejected claim again as a new draft that points back at it. Once only per rejected claim (a unique index backs the check), at most
     * `salora.insurance.max_resubmissions` times down a chain, and the new claim obeys every rule a first claim does (cover, balance, filing deadline, pre-authorization).
     * The note says what was corrected; it is required because resubmitting the same claim unchanged is the usual way to be rejected twice.
     */
    public function resubmit(string $claimId, ?int $amount, string $note, ?string $preAuthId, User $actor): Claim
    {
        return DB::transaction(function () use ($claimId, $amount, $note, $preAuthId, $actor) {
            [$parent] = $this->lockClaimAndInvoice($claimId);
            if ($parent->status !== 'rejected') {
                throw new FinanceException('claim_not_rejected', 'Only a rejected claim can be resubmitted.', 409);
            }
            if ($parent->resubmitted_as !== null) {
                throw new FinanceException('already_resubmitted', 'This claim has already been resubmitted.', 409);
            }
            $max = (int) config('salora.insurance.max_resubmissions', 2);
            if ((int) $parent->resubmission_count >= $max) {
                throw new FinanceException('resubmission_limit', "A claim can be resubmitted at most {$max} times.", 409);
            }
            $new = $this->createClaim($parent->invoice_id, $parent->policy_id, $amount ?? (int) $parent->claimed_minor, $actor, $preAuthId ?? $parent->pre_authorization_id, $parent, $note);
            $parent->resubmitted_as = $new->id;
            $parent->save();
            $this->audit->record('claim.resubmitted', ['entity_type' => 'claim', 'entity_id' => $parent->id, 'facility_id' => $parent->facility_id, 'justification' => $note, 'changes' => ['new_claim_id' => $new->id]]);

            return $new;
        });
    }

    /**
     * What insurers still owe, by insurer and age. Submitted claims count at the amount claimed, approved ones at the approved amount not yet paid;
     * age runs from submission. Draft, rejected, settled, closed and cancelled claims owe nothing.
     *
     * @param  array<int,string>|null  $facilityIds
     * @return array<string, mixed>
     */
    public function aging(?array $facilityIds, ?\Illuminate\Support\Carbon $asOf = null): array
    {
        $asOf ??= now();
        $buckets = ['0_30' => 0, '31_60' => 0, '61_90' => 0, 'over_90' => 0];
        $claims = Claim::query()->whereIn('status', ['submitted', 'adjudicated'])->when($facilityIds !== null, fn ($q) => $q->whereIn('facility_id', $facilityIds))->get();
        $names = Insurer::query()->whereIn('id', $claims->pluck('insurer_id')->unique())->pluck('name', 'id');
        $by = [];
        foreach ($claims as $c) {
            $owed = $c->status === 'submitted' ? (int) $c->claimed_minor : (int) $c->approved_minor - (int) $c->settled_minor;
            if ($owed <= 0) {
                continue;
            }
            $age = (int) $c->submitted_at->copy()->startOfDay()->diffInDays($asOf->copy()->startOfDay());
            $b = $age <= 30 ? '0_30' : ($age <= 60 ? '31_60' : ($age <= 90 ? '61_90' : 'over_90'));
            $by[$c->insurer_id] ??= ['insurer_id' => $c->insurer_id, 'insurer' => $names[$c->insurer_id] ?? null, 'claims' => 0, 'owed_minor' => 0, 'buckets_minor' => $buckets];
            $by[$c->insurer_id]['claims']++;
            $by[$c->insurer_id]['owed_minor'] += $owed;
            $by[$c->insurer_id]['buckets_minor'][$b] += $owed;
            $buckets[$b] += $owed;
        }
        usort($by, fn ($a, $b) => $b['owed_minor'] <=> $a['owed_minor']);

        return ['as_of' => $asOf->toDateString(), 'owed_minor' => array_sum($buckets), 'buckets_minor' => $buckets, 'insurers' => array_values($by), 'currency' => 'NGN'];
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
