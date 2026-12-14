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
    public function createClaim(string $invoiceId, string $policyId, int $amount, User $actor, ?string $preAuthId = null, ?Claim $resubmits = null, ?string $note = null, ?array $lines = null): Claim
    {
        return DB::transaction(function () use ($invoiceId, $policyId, $amount, $actor, $preAuthId, $resubmits, $note, $lines) {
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
            $lineRows = $lines !== null ? $this->claimLines($invoice, $lines) : null;
            if ($lineRows !== null) {
                $amount = (int) array_sum(array_column($lineRows, 'claimed_minor'));
            }
            // What the patient carries first: the policy's yearly deductible and a fixed co-payment. Only the rest is shared at the cover percentage.
            [$deductibleTotal, $copayTotal, $deductibleNew, $copayNew] = $this->patientShare($invoice, $policy);
            // Cover limit counts what is already with insurers (open claims included), so two claims cannot exceed the policy share.
            $open = (int) Claim::query()->where('invoice_id', $invoice->id)->whereIn('status', ['draft', 'submitted', 'adjudicated', 'settled'])
                ->selectRaw('coalesce(sum(case when approved_minor is null then claimed_minor else approved_minor end),0) as t')->value('t');
            $chargeable = max(0, (int) $invoice->total_minor - (int) $invoice->credited_minor);
            $coverCap = intdiv(max(0, $chargeable - $deductibleTotal - $copayTotal) * (int) $policy->coverage_percent, 100);
            if ($amount <= 0 || $amount + $open > $coverCap) {
                throw new FinanceException('exceeds_cover', 'The claim is more than this policy covers for the invoice.', 422, ['claimable_minor' => max(0, $coverCap - $open), 'deductible_minor' => $deductibleTotal, 'copay_minor' => $copayTotal]);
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
                'number' => 'CLM-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'claim'), 6, '0', STR_PAD_LEFT), 'claimed_minor' => $amount, 'created_by' => $actor->id,
                'deductible_applied_minor' => $deductibleNew, 'copay_applied_minor' => $copayNew]);
            $claim->status = 'draft';
            $claim->save();
            foreach ($lineRows ?? [] as $row) {
                DB::table('claim_lines')->insert($row + ['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $claim->organization_id, 'claim_id' => $claim->id]);
            }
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
    public function adjudicate(string $claimId, ?int $approved, ?string $authorizationCode, ?string $rejectionReason, User $actor, ?array $lineDecisions = null): Claim
    {
        return DB::transaction(function () use ($claimId, $approved, $authorizationCode, $rejectionReason, $actor, $lineDecisions) {
            [$claim, $invoice] = $this->lockClaimAndInvoice($claimId);
            if ($claim->status !== 'submitted') {
                throw new FinanceException('claim_not_submitted', 'Only a submitted claim can be adjudicated.', 409);
            }
            $claimLines = DB::table('claim_lines')->where('organization_id', $claim->organization_id)->where('claim_id', $claim->id)->get();
            if ($claimLines->isNotEmpty()) {
                if ($lineDecisions === null) {
                    throw new FinanceException('line_decisions_required', 'This claim is made of lines: give the insurer\'s decision for each one.', 422, ['lines' => $claimLines->pluck('invoice_item_id')->all()]);
                }
                [$approved, $rejectionReason] = $this->applyLineDecisions($claimLines, $lineDecisions);
            } elseif ($lineDecisions !== null) {
                throw new FinanceException('not_a_lines_claim', 'This claim has no lines.', 422);
            } elseif ($approved === null) {
                throw new FinanceException('invalid_approved_amount', 'Give the approved amount.');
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

    /**
     * Per-line decisions: every line must be answered, an approval cannot exceed what was claimed for the line, and a line not fully approved needs a reason.
     *
     * @param  \Illuminate\Support\Collection  $claimLines
     * @return array{0: int, 1: ?string} the total approved and the reasons, joined
     */
    private function applyLineDecisions($claimLines, array $decisions): array
    {
        $byItem = collect($decisions)->keyBy('invoice_item_id');
        if ($byItem->count() !== count($decisions) || $byItem->keys()->diff($claimLines->pluck('invoice_item_id'))->isNotEmpty() || $claimLines->pluck('invoice_item_id')->diff($byItem->keys())->isNotEmpty()) {
            throw new FinanceException('line_decisions_mismatch', 'Give exactly one decision for every line of the claim.', 422);
        }
        $approved = 0;
        $reasons = [];
        foreach ($claimLines as $line) {
            $d = $byItem[$line->invoice_item_id];
            $a = (int) $d['approved_minor'];
            if ($a < 0 || $a > (int) $line->claimed_minor) {
                throw new FinanceException('invalid_approved_amount', "'{$line->description}': the approved amount must be between zero and the amount claimed.", 422);
            }
            $reason = isset($d['rejection_reason']) ? trim((string) $d['rejection_reason']) : '';
            if ($a < (int) $line->claimed_minor && $reason === '') {
                throw new FinanceException('rejection_reason_required', "Say why '{$line->description}' was not fully approved.", 422);
            }
            DB::table('claim_lines')->where('id', $line->id)->update(['approved_minor' => $a, 'rejection_reason' => $a < (int) $line->claimed_minor ? mb_substr($reason, 0, 300) : null]);
            $approved += $a;
            if ($a < (int) $line->claimed_minor) {
                $reasons[] = "{$line->description}: {$reason}";
            }
        }

        return [$approved, $reasons === [] ? null : mb_substr(implode(' | ', $reasons), 0, 500)];
    }

    /**
     * The deductible and fixed co-payment the patient carries on this invoice, and how much of each this claim newly accounts for. The deductible is the
     * policy's yearly amount less what claims on OTHER invoices in the same calendar year already used; once an invoice has claims its figures are fixed.
     *
     * @return array{0: int, 1: int, 2: int, 3: int} deductible, co-pay (whole invoice), deductible new, co-pay new
     */
    private function patientShare(Invoice $invoice, PatientPolicy $policy): array
    {
        $chargeable = max(0, (int) $invoice->total_minor - (int) $invoice->credited_minor);
        $mine = Claim::query()->where('invoice_id', $invoice->id)->where('policy_id', $policy->id)->whereNotIn('status', ['cancelled', 'rejected']);
        if ((clone $mine)->exists()) {
            $d = (int) (clone $mine)->sum('deductible_applied_minor');
            $c = (int) (clone $mine)->sum('copay_applied_minor');

            return [$d, $c, 0, 0];
        }
        $used = (int) Claim::query()->where('policy_id', $policy->id)->where('invoice_id', '!=', $invoice->id)->whereNotIn('status', ['cancelled', 'rejected'])->whereYear('created_at', now()->year)->sum('deductible_applied_minor');
        $deductible = min(max(0, (int) $policy->annual_deductible_minor - $used), $chargeable);
        $copay = min((int) $policy->copay_fixed_minor, max(0, $chargeable - $deductible));

        return [$deductible, $copay, $deductible, $copay];
    }

    /**
     * Lines of a claim: invoice items, each with the amount claimed for it (at most the line total), none already claimed on a live claim.
     *
     * @param  array<int, array{invoice_item_id: string, amount_minor: int}>  $lines
     * @return array<int, array{invoice_item_id: string, description: string, claimed_minor: int}>
     */
    private function claimLines(Invoice $invoice, array $lines): array
    {
        $out = [];
        $seen = [];
        foreach ($lines as $l) {
            $item = \App\Modules\Finance\Models\InvoiceItem::query()->where('invoice_id', $invoice->id)->find($l['invoice_item_id'] ?? '') ?? throw new FinanceException('item_not_found', 'That line is not on this invoice.', 404);
            if (isset($seen[$item->id])) {
                throw new FinanceException('duplicate_line', 'A line can appear once in a claim.', 422);
            }
            $seen[$item->id] = true;
            $a = (int) ($l['amount_minor'] ?? 0);
            if ($a < 1 || $a > (int) $item->line_total_minor) {
                throw new FinanceException('invalid_line_amount', "'{$item->description}': the amount must be between 1 and the line total.", 422, ['line_total_minor' => (int) $item->line_total_minor]);
            }
            $taken = DB::table('claim_lines as cl')->join('claims as c', 'c.id', '=', 'cl.claim_id')->where('cl.organization_id', $invoice->organization_id)->where('cl.invoice_item_id', $item->id)->whereNotIn('c.status', ['cancelled', 'rejected'])->exists();
            if ($taken) {
                throw new FinanceException('line_already_claimed', "'{$item->description}' is already on another claim.", 409);
            }
            $out[] = ['invoice_item_id' => $item->id, 'description' => mb_substr($item->description, 0, 255), 'claimed_minor' => $a];
        }

        return $out;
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
            $parentLines = DB::table('claim_lines')->where('organization_id', $parent->organization_id)->where('claim_id', $parent->id)->get(['invoice_item_id', 'claimed_minor']);
            if ($parentLines->isNotEmpty() && $amount !== null) {
                throw new FinanceException('lines_claim_amount_fixed', 'This claim is made of lines; the amount follows the lines and cannot be overridden.', 422);
            }
            $new = $this->createClaim($parent->invoice_id, $parent->policy_id, $amount ?? (int) $parent->claimed_minor, $actor, $preAuthId ?? $parent->pre_authorization_id, $parent, $note,
                $parentLines->isEmpty() ? null : $parentLines->map(fn ($l) => ['invoice_item_id' => $l->invoice_item_id, 'amount_minor' => (int) $l->claimed_minor])->all());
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
