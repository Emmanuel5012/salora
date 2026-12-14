<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Communication\Services\Notifier;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Referral;
use App\Modules\Communication\Services\MessagingService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientConsent;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Referral workflow.
 *
 *   issued ──► accepted ──► completed (outcome required)
 *     │  └───► declined (reason required)
 *     └──────► cancelled (reason required; also from accepted; referring side only)
 *
 * Two sides take part. The SENDING side is staff of the encounter's facility. The RECEIVING side is staff of `to_facility_id` when the destination is a facility in this
 * organization; for an outside provider (`to_name`) nobody on the other side uses this system, so the sending side records the response.
 * Closed referrals (completed, declined, cancelled) never change again.
 */
class ReferralService
{
    public const TRANSITIONS = ['issued' => ['accepted', 'declined', 'cancelled'], 'accepted' => ['completed', 'cancelled']];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSequence $numbers,
        private readonly AuditLogger $audit,
        private readonly ClinicalAccess $access,
    ) {}

    public function issue(Encounter $encounter, array $data, User $by): Referral
    {
        if ($encounter->status === 'cancelled') {
            throw new ClinicalException('encounter_cancelled', 'A cancelled encounter cannot have referrals.', 409);
        }
        if (! empty($data['to_facility_id']) && $data['to_facility_id'] === $encounter->facility_id) {
            throw new ClinicalException('self_referral', 'The destination is the facility the patient is already at.', 422);
        }

        // A referral shares the patient's information with someone else, so the patient's consent to sharing (data_sharing) must stand. Without it a reason of at
        // least 15 characters records why the referral went ahead anyway (an emergency, say); it is stored and audited.
        $consentOverride = $data['consent_override_reason'] ?? null;
        unset($data['consent_override_reason']);
        $basis = $this->hasConsent($encounter->patient_id) ? 'consent' : null;
        if ($basis === null) {
            if ($consentOverride === null || mb_strlen(trim($consentOverride)) < 15) {
                throw new ClinicalException('consent_required', 'The patient has not consented to their information being shared. Record their consent, or give a reason for going ahead.', 409);
            }
            $basis = 'override';
        }

        return DB::transaction(function () use ($encounter, $data, $by, $basis, $consentOverride) {
            $existing = Referral::query()->where('encounter_id', $encounter->id)->whereIn('status', ['issued', 'accepted'])->get()
                ->first(fn (Referral $r) => $this->sameDestination($r, $data) && mb_strtolower((string) $r->specialty) === mb_strtolower((string) ($data['specialty'] ?? '')));
            if ($existing) {
                throw new ClinicalException('duplicate_referral', "An open referral to the same destination and specialty already exists ({$existing->referral_number}).", 409);
            }
            $referral = Referral::query()->create($data + ['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'status' => 'issued', 'created_by' => $by->id, 'consent_basis' => $basis, 'consent_override_reason' => $basis === 'override' ? trim($consentOverride) : null,
                'referral_number' => 'RFL-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'referral'), 6, '0', STR_PAD_LEFT)]);
            $this->audit->record('referral.issued', ['entity_type' => 'referral', 'entity_id' => $referral->id, 'facility_id' => $encounter->facility_id,
                'changes' => ['to_facility_id' => $referral->to_facility_id, 'urgency' => $referral->urgency]]);
            if ($basis === 'override') {
                $this->audit->record('referral.consent_override', ['entity_type' => 'referral', 'entity_id' => $referral->id, 'facility_id' => $encounter->facility_id, 'justification' => $consentOverride]);
            }
            Notifier::safely(function () use ($referral, $encounter, $by) {
                $patient = Patient::query()->find($referral->patient_id);
                $where = $referral->to_facility_id ? (\App\Modules\Facilities\Models\Facility::query()->whereKey($referral->to_facility_id)->value('name') ?? 'another facility') : $referral->to_name;
                $from = \App\Modules\Facilities\Models\Facility::query()->whereKey($encounter->facility_id)->value('name') ?? 'the hospital';
                if ($patient) {
                    app(MessagingService::class)->toPatient($patient, 'referral_issued', 'A referral has been made for you', "A referral has been made for you to {$where}. Please contact {$from} to arrange your visit.",
                        'transactional', 'self', 'referral', $referral->id, $by, 'referral:'.$referral->id);
                }
            });
            if ($referral->to_facility_id) {
                Notifier::safely(fn () => app(Notifier::class)->toPermission('referrals.manage', $referral->to_facility_id, 'referral_received',
                    ($referral->urgency === 'routine' ? 'A patient has been referred to your facility' : 'An '.$referral->urgency.' referral has been sent to your facility'),
                    'Open the incoming referrals list to read it.', 'referral', $referral->id, $by->id));
            }

            return $referral;
        });
    }

    /** @return array{sender: bool, receiver: bool} which side(s) of this referral the user is on; both false means the user is not party to it */
    public function sides(Referral $referral, User $user): array
    {
        $encounter = Encounter::query()->findOrFail($referral->encounter_id);
        $membership = $this->tenant->membership();

        return [
            'sender' => $this->access->modeFor($user, $encounter->facility_id, $encounter->patient_id) === 'normal',
            'receiver' => $referral->to_facility_id !== null && $membership->canAccessFacility($referral->to_facility_id),
        ];
    }

    public function transition(Referral $referral, string $to, User $by, ?string $reason, ?string $outcome): Referral
    {
        return DB::transaction(function () use ($referral, $to, $by, $reason, $outcome) {
            $referral = Referral::query()->whereKey($referral->id)->lockForUpdate()->firstOrFail();
            $sides = $this->sides($referral, $by);
            if (! in_array($to, self::TRANSITIONS[$referral->status] ?? [], true)) {
                throw new ClinicalException('invalid_transition', "A {$referral->status} referral cannot become {$to}.", 422);
            }

            // Who may act: the sending side cancels; the responding side (the receiving facility, or the sender when the destination is outside) accepts, declines and completes.
            $responder = $referral->to_facility_id !== null ? $sides['receiver'] : $sides['sender'];
            $allowed = $to === 'cancelled' ? $sides['sender'] : $responder;
            if (! $allowed) {
                throw new ClinicalException('not_permitted', $to === 'cancelled' ? 'Only the referring side can cancel a referral.' : 'Only the receiving side can respond to this referral.', 403);
            }
            if (in_array($to, ['declined', 'cancelled'], true) && ($reason === null || mb_strlen(trim($reason)) < 5)) {
                throw new ClinicalException('reason_required', 'Say why (at least 5 characters).', 422);
            }
            if ($to === 'completed' && ($outcome === null || mb_strlen(trim($outcome)) < 5)) {
                throw new ClinicalException('outcome_required', 'Record the outcome of the referral before completing it.', 422);
            }

            $update = ['status' => $to];
            if (in_array($to, ['accepted', 'declined'], true)) {
                $update += ['responded_by' => $by->id, 'responded_at' => now()];
            }
            if (in_array($to, ['declined', 'cancelled', 'completed'], true)) {
                $update['closed_at'] = now();
            }
            if ($reason !== null && in_array($to, ['declined', 'cancelled'], true)) {
                $update['status_reason'] = trim($reason);
            }
            if ($outcome !== null && $to === 'completed') {
                $update['outcome'] = trim($outcome);
            }
            $referral->fill($update)->save();
            $encounter = Encounter::query()->find($referral->encounter_id);
            $this->audit->record("referral.{$to}", ['entity_type' => 'referral', 'entity_id' => $referral->id, 'facility_id' => $encounter?->facility_id,
                'justification' => $update['status_reason'] ?? null, 'changes' => ['side' => $sides['sender'] && ! $sides['receiver'] ? 'sender' : ($sides['receiver'] && ! $sides['sender'] ? 'receiver' : 'both')]]);

            if ($referral->created_by && (int) $referral->created_by !== $by->id) {
                Notifier::safely(fn () => app(Notifier::class)->toUser((int) $referral->created_by, 'referral_'.$to, 'A referral you made was '.$to, 'Open the referral to see the answer.', 'referral', $referral->id, $encounter?->facility_id));
            }

            return $referral;
        });
    }

    /** The patient's latest data-sharing consent is granted and not revoked. */
    public function hasConsent(string $patientId): bool
    {
        $c = PatientConsent::query()->where('patient_id', $patientId)->where('type', 'data_sharing')->orderByDesc('id')->first();

        return $c !== null && $c->granted && $c->revoked_at === null;
    }

    /** May the RECEIVING side still read this referral? Yes if it went ahead on an override, or the consent it relied on still stands. */
    public function receiverMayRead(Referral $referral): bool
    {
        return $referral->consent_basis !== 'consent' || $this->hasConsent($referral->patient_id);
    }

    private function sameDestination(Referral $r, array $data): bool
    {
        if (! empty($data['to_facility_id'])) {
            return $r->to_facility_id === $data['to_facility_id'];
        }

        return $r->to_facility_id === null && mb_strtolower(trim((string) $r->to_name)) === mb_strtolower(trim((string) ($data['to_name'] ?? '')));
    }
}
