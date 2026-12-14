<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\DeathCertificate;
use App\Modules\Clinical\Models\DeathRecord;
use App\Modules\Clinical\Models\DiagnosisCatalogue;
use App\Modules\Clinical\Models\MortuaryCase;
use App\Modules\Clinical\Models\MortuaryEvent;
use App\Modules\Communication\Services\MessagingService;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientContact;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What follows a recorded death: the doctor's certificate of cause of death, the body's chain of custody in the mortuary, and telling the family.
 *
 * The certificate here is the hospital's own record of the doctor's statement. It is not a civil death registration and not a legal document; registering
 * a death is done with the authority, outside this system. The mortuary workflow does not look at the patient's bill: a body is never held for payment.
 */
class DeathAftercareService
{
    public const MANNERS = ['natural', 'accident', 'suicide', 'homicide', 'undetermined', 'pending_investigation'];

    public function __construct(private readonly TenantContext $tenant, private readonly NumberSequence $numbers, private readonly AuditLogger $audit, private readonly MessagingService $messaging) {}

    // ------------------------------------------------------------ certificate

    public function issueCertificate(DeathRecord $death, array $d, User $actor): DeathCertificate
    {
        return DB::transaction(function () use ($death, $d, $actor) {
            $death = DeathRecord::query()->whereKey($death->id)->lockForUpdate()->firstOrFail();
            if ($death->reversed_at !== null) {
                throw new ClinicalException('death_reversed', 'This death record was reversed.', 409);
            }
            if (DeathCertificate::query()->where('death_record_id', $death->id)->whereNull('voided_at')->exists()) {
                throw new ClinicalException('certificate_exists', 'A certificate has already been issued for this death. Void it first to issue a corrected one.', 409);
            }
            if (! empty($d['underlying_code']) && ! DiagnosisCatalogue::query()->where('code', $d['underlying_code'])->where('is_active', true)->exists()) {
                throw new ClinicalException('unknown_code', 'That diagnosis code is not in the catalogue.', 422);
            }
            $cert = DeathCertificate::query()->create(['death_record_id' => $death->id, 'patient_id' => $death->patient_id,
                'number' => 'DC-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'death-certificate'), 6, '0', STR_PAD_LEFT),
                'immediate_cause' => trim($d['immediate_cause']), 'antecedent_cause' => $d['antecedent_cause'] ?? null, 'underlying_cause' => $d['underlying_cause'] ?? null,
                'underlying_code' => $d['underlying_code'] ?? null, 'contributing_conditions' => $d['contributing_conditions'] ?? null, 'manner' => $d['manner'],
                'coroner_referral_required' => $d['manner'] !== 'natural', 'certified_by' => $actor->id, 'certified_at' => now(), 'active_key' => $death->id]);
            $this->audit->record('death_certificate.issued', ['entity_type' => 'death_certificate', 'entity_id' => $cert->id, 'facility_id' => $death->facility_id,
                'changes' => ['manner' => $cert->manner, 'coroner_referral_required' => $cert->coroner_referral_required]]);

            return $cert;
        });
    }

    public function voidCertificate(DeathCertificate $cert, string $reason, User $actor): DeathCertificate
    {
        return DB::transaction(function () use ($cert, $reason, $actor) {
            $cert = DeathCertificate::query()->whereKey($cert->id)->lockForUpdate()->firstOrFail();
            if ($cert->voided_at !== null) {
                throw new ClinicalException('already_voided', 'This certificate is already void.', 409);
            }
            if (MortuaryCase::query()->where('death_record_id', $cert->death_record_id)->where('status', 'released')->exists()) {
                throw new ClinicalException('already_released', 'The body has been released against this certificate; it cannot be voided.', 409);
            }
            $cert->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason, 'active_key' => null])->save();
            $this->audit->record('death_certificate.voided', ['entity_type' => 'death_certificate', 'entity_id' => $cert->id, 'justification' => $reason]);

            return $cert;
        });
    }

    /** @return array<string, mixed> */
    public function certificateDocument(DeathCertificate $cert): array
    {
        $death = DeathRecord::query()->findOrFail($cert->death_record_id);
        $patient = Patient::query()->find($cert->patient_id);
        $facility = Facility::query()->find($death->facility_id);

        return ['type' => 'medical_certificate_of_cause_of_death', 'number' => $cert->number, 'status' => $cert->voided_at ? 'void' : 'issued',
            'notice' => 'The hospital\'s record of the certifying doctor\'s statement. This is not a civil death registration.',
            'facility' => ['organization' => DB::table('organizations')->where('id', $cert->organization_id)->value('name'), 'name' => $facility?->name,
                'address' => $facility ? trim(implode(', ', array_filter([$facility->address_line, $facility->city, $facility->state]))) : null],
            'deceased' => ['name' => $patient ? trim($patient->first_name.' '.$patient->last_name) : null, 'mrn' => $patient?->mrn, 'sex' => $patient?->sex, 'date_of_birth' => $patient?->date_of_birth?->toDateString()],
            'death' => ['died_at' => $death->died_at->toIso8601String(), 'place' => $death->place],
            'cause' => ['immediate' => $cert->immediate_cause, 'antecedent' => $cert->antecedent_cause, 'underlying' => $cert->underlying_cause, 'underlying_code' => $cert->underlying_code, 'contributing' => $cert->contributing_conditions],
            'manner' => $cert->manner, 'coroner_referral_required' => $cert->coroner_referral_required,
            'certified_by' => User::query()->whereKey($cert->certified_by)->value('name'), 'certified_at' => $cert->certified_at->toIso8601String(),
            'void' => $cert->voided_at ? ['at' => $cert->voided_at->toIso8601String(), 'reason' => $cert->void_reason] : null];
    }

    // ------------------------------------------------------------ mortuary

    public function receive(DeathRecord $death, ?string $location, ?string $belongings, User $actor): MortuaryCase
    {
        return DB::transaction(function () use ($death, $location, $belongings, $actor) {
            $death = DeathRecord::query()->whereKey($death->id)->lockForUpdate()->firstOrFail();
            if ($death->reversed_at !== null) {
                throw new ClinicalException('death_reversed', 'This death record was reversed.', 409);
            }
            if (MortuaryCase::query()->where('death_record_id', $death->id)->whereIn('status', ['received', 'released'])->exists()) {
                throw new ClinicalException('already_received', 'The body has already been received into the mortuary.', 409);
            }
            $case = MortuaryCase::query()->create(['death_record_id' => $death->id, 'patient_id' => $death->patient_id, 'facility_id' => $death->facility_id,
                'tag_number' => 'MORT-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'mortuary'), 6, '0', STR_PAD_LEFT), 'status' => 'received', 'location' => $location,
                'belongings' => $belongings, 'received_by' => $actor->id, 'received_at' => now(), 'active_key' => $death->id]);
            $this->event($case, 'received', $actor, $location ? "Placed at {$location}" : null);
            $this->audit->record('mortuary.received', ['entity_type' => 'mortuary_case', 'entity_id' => $case->id, 'facility_id' => $case->facility_id]);

            return $case;
        });
    }

    public function move(MortuaryCase $case, string $location, User $actor): MortuaryCase
    {
        return $this->liveCase($case, function (MortuaryCase $c) use ($location, $actor) {
            $c->forceFill(['location' => $location])->save();
            $this->event($c, 'moved', $actor, "Moved to {$location}");
        });
    }

    public function hold(MortuaryCase $case, string $reason, ?string $note, User $actor): MortuaryCase
    {
        return $this->liveCase($case, function (MortuaryCase $c) use ($reason, $note, $actor) {
            if ($c->hold_reason !== null) {
                throw new ClinicalException('already_on_hold', 'A hold is already in place.', 409);
            }
            $c->forceFill(['hold_reason' => $reason, 'hold_note' => $note])->save();
            $this->event($c, 'hold', $actor, "{$reason} hold".($note ? ": {$note}" : ''));
            $this->audit->record('mortuary.hold_placed', ['entity_type' => 'mortuary_case', 'entity_id' => $c->id, 'facility_id' => $c->facility_id, 'justification' => $note, 'changes' => ['reason' => $reason]]);
        });
    }

    public function liftHold(MortuaryCase $case, string $reference, User $actor): MortuaryCase
    {
        return $this->liftHoldLocked($case, $reference, $actor);
    }

    /**
     * Hand the body to the family. Needs: a standing certificate, no hold, and a certificate whose manner is natural unless a coroner's clearance was recorded
     * by lifting the hold. The person collecting is recorded with the identity document they showed (encrypted).
     */
    public function release(MortuaryCase $case, string $name, string $relationship, string $idType, string $idReference, User $actor): MortuaryCase
    {
        return $this->liveCase($case, function (MortuaryCase $c) use ($name, $relationship, $idType, $idReference, $actor) {
            if ($c->hold_reason !== null) {
                throw new ClinicalException('on_hold', "The body is on a {$c->hold_reason} hold and cannot be released.", 409);
            }
            $cert = DeathCertificate::query()->where('death_record_id', $c->death_record_id)->whereNull('voided_at')->first();
            if (! $cert) {
                throw new ClinicalException('certificate_required', 'A medical certificate of cause of death must be issued before the body is released.', 409);
            }
            if ($cert->coroner_referral_required && ! MortuaryEvent::query()->where('case_id', $c->id)->where('event', 'hold_lifted')->exists()) {
                throw new ClinicalException('coroner_clearance_required', 'This death was not certified as natural. Place a coroner hold and lift it with the clearance reference before releasing the body.', 409);
            }
            $c->forceFill(['status' => 'released', 'released_at' => now(), 'released_by' => $actor->id, 'released_to_name' => $name, 'released_to_relationship' => $relationship,
                'released_to_id' => $idType.': '.$idReference, 'active_key' => null])->save();
            $this->event($c, 'released', $actor, "Released to {$name} ({$relationship})");
            $this->audit->record('mortuary.released', ['entity_type' => 'mortuary_case', 'entity_id' => $c->id, 'facility_id' => $c->facility_id]);
        });
    }

    // ------------------------------------------------------------ family

    /**
     * Queue a message to each next-of-kin contact asking them to contact the hospital. It deliberately does not say that the patient has died or give any
     * detail: news of a death is given in person or by a clinician's call, and SMS and email are not private. One message per contact per death.
     *
     * @return array{queued: int, skipped: int, contacts: int}
     */
    public function notifyNextOfKin(DeathRecord $death, User $actor): array
    {
        $patient = Patient::query()->findOrFail($death->patient_id);
        $facility = Facility::query()->find($death->facility_id);
        $contacts = PatientContact::query()->where('patient_id', $patient->id)->where('kind', 'next_of_kin')->get();
        if ($contacts->isEmpty()) {
            throw new ClinicalException('no_next_of_kin', 'There is no next-of-kin contact on the patient record.', 422);
        }
        $body = 'Please contact '.($facility?->name ?? 'the hospital').' as soon as you can regarding your relative. Ask for the doctor in charge.';
        $queued = 0;
        $skipped = 0;
        foreach ($contacts as $c) {
            foreach (['sms' => $c->phone, 'email' => $c->email] as $channel => $address) {
                if (! $address) {
                    continue;
                }
                $m = $this->messaging->toAddress($channel, (string) $address, 'next_of_kin_contact_request', 'Please contact the hospital', $body, 'transactional', $actor, "nok:{$death->id}:{$c->id}:{$channel}");
                $m ? $queued++ : $skipped++;
            }
        }
        $death->forceFill(['next_of_kin_notified_at' => now(), 'next_of_kin_notified_by' => $actor->id, 'next_of_kin_notified_count' => (int) $death->next_of_kin_notified_count + $queued])->save();
        $this->audit->record('patient.next_of_kin_notified', ['entity_type' => 'patient', 'entity_id' => $death->patient_id, 'facility_id' => $death->facility_id, 'changes' => ['queued' => $queued, 'already_queued' => $skipped]]);

        return ['queued' => $queued, 'skipped' => $skipped, 'contacts' => $contacts->count()];
    }

    // ------------------------------------------------------------ internals

    private function liftHoldLocked(MortuaryCase $case, string $reference, User $actor): MortuaryCase
    {
        return $this->liveCase($case, function (MortuaryCase $c) use ($reference, $actor) {
            if ($c->hold_reason === null) {
                throw new ClinicalException('not_on_hold', 'There is no hold to lift.', 409);
            }
            $this->event($c, 'hold_lifted', $actor, "{$c->hold_reason} hold lifted: ref {$reference}");
            $this->audit->record('mortuary.hold_lifted', ['entity_type' => 'mortuary_case', 'entity_id' => $c->id, 'facility_id' => $c->facility_id, 'justification' => $reference]);
            $c->forceFill(['hold_reason' => null, 'hold_note' => null])->save();
        });
    }

    private function liveCase(MortuaryCase $case, callable $work): MortuaryCase
    {
        return DB::transaction(function () use ($case, $work) {
            $c = MortuaryCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();
            if ($c->status !== 'received') {
                throw new ClinicalException('case_closed', "This mortuary case is {$c->status}.", 409);
            }
            $work($c);

            return $c->refresh();
        });
    }

    private function event(MortuaryCase $case, string $event, User $actor, ?string $note): void
    {
        MortuaryEvent::query()->create(['case_id' => $case->id, 'event' => $event, 'note' => $note, 'actor_user_id' => $actor->id, 'occurred_at' => now()]);
    }
}
