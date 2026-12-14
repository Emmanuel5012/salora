<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Exceptions\FinanceException;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\Insurer;
use App\Modules\Finance\Models\PatientPolicy;
use App\Modules\Finance\Models\PreAuthorization;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Pre-authorization: the insurer's agreement, before the service, to pay for it. As with claims there is no connection to any insurer: staff ask the payer
 * outside this system and record the answer here. An approval carries an authorization code, an approved amount and an end date, and claims drawn on it
 * cannot exceed it.
 */
class PreAuthorizationService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSequence $numbers,
        private readonly InsuranceService $insurance,
        private readonly AuditLogger $audit,
    ) {}

    public function request(string $patientId, string $policyId, string $facilityId, string $description, int $estimated, User $actor): PreAuthorization
    {
        $policy = PatientPolicy::query()->findOrFail($policyId);
        if ($policy->patient_id !== $patientId) {
            throw new FinanceException('policy_patient_mismatch', 'That policy belongs to a different patient.', 422);
        }
        if (! $this->insurance->policyIsValid($policy)) {
            throw new FinanceException('policy_not_valid', 'The policy is inactive or outside its validity dates.', 422);
        }
        if (! Insurer::query()->whereKey($policy->insurer_id)->where('is_active', true)->exists()) {
            throw new FinanceException('insurer_inactive', 'This insurer is no longer active.', 422);
        }

        return DB::transaction(function () use ($patientId, $policy, $facilityId, $description, $estimated, $actor) {
            $pa = PreAuthorization::query()->create(['facility_id' => $facilityId, 'patient_id' => $patientId, 'policy_id' => $policy->id, 'insurer_id' => $policy->insurer_id,
                'number' => 'PA-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'preauth'), 6, '0', STR_PAD_LEFT), 'description' => trim($description),
                'estimated_minor' => $estimated, 'status' => 'requested', 'requested_by' => $actor->id]);
            $this->audit->record('preauth.requested', ['entity_type' => 'pre_authorization', 'entity_id' => $pa->id, 'facility_id' => $facilityId, 'changes' => ['estimated_minor' => $estimated]]);

            return $pa;
        });
    }

    /** Record the insurer's answer. An approval needs the code the insurer gave, an amount and an end date; a refusal needs the reason. */
    public function decide(PreAuthorization $pa, string $outcome, ?string $code, ?int $approved, ?string $validUntil, ?string $note, User $actor): PreAuthorization
    {
        return DB::transaction(function () use ($pa, $outcome, $code, $approved, $validUntil, $note, $actor) {
            $pa = PreAuthorization::query()->whereKey($pa->id)->lockForUpdate()->firstOrFail();
            if ($pa->status !== 'requested') {
                throw new FinanceException('preauth_not_pending', "A {$pa->status} pre-authorization cannot be decided again.", 409);
            }
            if ($outcome === 'approved') {
                if ($code === null || trim($code) === '' || $approved === null || $approved < 1 || $validUntil === null) {
                    throw new FinanceException('approval_details_required', 'An approval needs the authorization code, the approved amount and the date it is valid until.', 422);
                }
                if (now()->startOfDay()->gt(\Illuminate\Support\Carbon::parse($validUntil))) {
                    throw new FinanceException('valid_until_in_past', 'The approval is already past its valid-until date.', 422);
                }
                $pa->fill(['status' => 'approved', 'authorization_code' => trim($code), 'approved_minor' => $approved, 'valid_until' => $validUntil, 'decision_note' => $note]);
            } else {
                if ($note === null || mb_strlen(trim($note)) < 5) {
                    throw new FinanceException('reason_required', 'Say why the pre-authorization was declined.', 422);
                }
                $pa->fill(['status' => 'declined', 'decision_note' => trim($note)]);
            }
            $pa->fill(['decided_by' => $actor->id, 'decided_at' => now()])->save();
            $this->audit->record("preauth.{$pa->status}", ['entity_type' => 'pre_authorization', 'entity_id' => $pa->id, 'facility_id' => $pa->facility_id, 'justification' => $outcome === 'declined' ? $note : null,
                'changes' => ['approved_minor' => $pa->approved_minor, 'valid_until' => $validUntil]]);

            return $pa;
        });
    }

    public function cancel(PreAuthorization $pa, User $actor): PreAuthorization
    {
        return DB::transaction(function () use ($pa) {
            $pa = PreAuthorization::query()->whereKey($pa->id)->lockForUpdate()->firstOrFail();
            if ($pa->status !== 'requested') {
                throw new FinanceException('preauth_not_pending', 'Only a request still waiting for the insurer can be cancelled.', 409);
            }
            $pa->forceFill(['status' => 'cancelled'])->save();
            $this->audit->record('preauth.cancelled', ['entity_type' => 'pre_authorization', 'entity_id' => $pa->id, 'facility_id' => $pa->facility_id]);

            return $pa;
        });
    }

    /** What is left of an approval after the claims already drawn on it (cancelled and rejected claims give their share back). */
    public function remaining(PreAuthorization $pa): int
    {
        $used = (int) Claim::query()->where('pre_authorization_id', $pa->id)->whereNotIn('status', ['cancelled', 'rejected'])->sum('claimed_minor');

        return max(0, (int) $pa->approved_minor - $used);
    }

    /** Refuse unless this pre-authorization can carry a claim of this size for this policy. */
    public function assertUsable(PreAuthorization $pa, string $policyId, int $amount): void
    {
        if ($pa->policy_id !== $policyId) {
            throw new FinanceException('preauth_policy_mismatch', 'That pre-authorization was given for a different policy.', 422);
        }
        if ($pa->effectiveStatus() !== 'approved') {
            throw new FinanceException('preauth_not_usable', 'That pre-authorization is '.$pa->effectiveStatus().', not approved and current.', 422);
        }
        if ($amount > $this->remaining($pa)) {
            throw new FinanceException('exceeds_preauth', 'The claim is more than this pre-authorization still covers.', 422, ['remaining_minor' => $this->remaining($pa)]);
        }
    }

    /** @return array<string, mixed> */
    public function present(PreAuthorization $pa): array
    {
        return ['id' => $pa->id, 'number' => $pa->number, 'facility_id' => $pa->facility_id, 'patient_id' => $pa->patient_id, 'policy_id' => $pa->policy_id, 'insurer_id' => $pa->insurer_id,
            'description' => $pa->description, 'estimated_minor' => $pa->estimated_minor, 'status' => $pa->status, 'effective_status' => $pa->effectiveStatus(),
            'authorization_code' => $pa->authorization_code, 'approved_minor' => $pa->approved_minor, 'remaining_minor' => $pa->status === 'approved' ? $this->remaining($pa) : null,
            'valid_until' => $pa->valid_until?->toDateString(), 'decision_note' => $pa->decision_note, 'requested_by' => $pa->requested_by, 'decided_by' => $pa->decided_by,
            'decided_at' => $pa->decided_at, 'created_at' => $pa->created_at];
    }
}
