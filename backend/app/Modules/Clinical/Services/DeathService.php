<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\DeathRecord;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Services\AdmissionService;
use App\Modules\Operations\Services\EmergencyService;
use App\Modules\Operations\Services\TheatreService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\WaitlistEntry;
use App\Modules\Scheduling\Services\AppointmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recording a death. It changes the patient record (status `deceased`, `deceased_at`), which stops new encounters, orders and bookings for them, and
 * it closes what was still open for that patient so nothing is left running for someone who has died: the admission is discharged (bed released),
 * open encounters and emergency visits are closed, future appointments and waiting-list entries are cancelled, and prescriptions not yet dispensed are
 * cancelled. Lab and imaging requests already in progress are left to finish. Billing is untouched (an estate can still be invoiced and pay).
 *
 * Only a doctor records it, and a mistaken record can be reversed (with a reason, by someone with a separate permission, audited), but the things it
 * cancelled are not brought back: they must be re-booked by hand.
 */
class DeathService
{
    public const PLACES = ['ward', 'ed', 'clinic', 'home', 'in_transit', 'other'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{encounter_id?: ?string, admission_id?: ?string, ed_visit_id?: ?string}  $context  records the death arose from; these are already closed by the caller
     */
    public function record(Patient $patient, Carbon $diedAt, string $place, string $facilityId, ?string $cause, User $actor, array $context = []): DeathRecord
    {
        return DB::transaction(function () use ($patient, $diedAt, $place, $facilityId, $cause, $actor, $context) {
            $patient = Patient::query()->whereKey($patient->id)->lockForUpdate()->firstOrFail();
            if ($patient->status === 'deceased') {
                throw new ClinicalException('already_deceased', 'A death is already recorded for this patient.', 409);
            }
            if ($patient->status === 'merged') {
                throw new ClinicalException('patient_merged', 'This record was merged into another. Record the death on the surviving record.', 422);
            }
            if ($diedAt->gt(now()->addMinutes(5))) {
                throw new ClinicalException('died_at_in_future', 'The time of death cannot be in the future.', 422);
            }
            if ($patient->date_of_birth && $diedAt->lt($patient->date_of_birth->copy()->startOfDay())) {
                throw new ClinicalException('died_before_birth', 'The time of death is before the date of birth.', 422);
            }

            $effects = $this->closeOpenItems($patient, $actor, $context);
            $record = DeathRecord::query()->create(['patient_id' => $patient->id, 'facility_id' => $facilityId, 'encounter_id' => $context['encounter_id'] ?? null,
                'admission_id' => $context['admission_id'] ?? null, 'ed_visit_id' => $context['ed_visit_id'] ?? null, 'died_at' => $diedAt, 'place' => $place,
                'cause_of_death' => $cause !== null && trim($cause) !== '' ? trim($cause) : null, 'certified_by' => $actor->id, 'active_key' => $patient->id, 'effects' => $effects]);
            $patient->forceFill(['status' => 'deceased', 'deceased_at' => $diedAt])->save();
            $this->audit->record('patient.death_recorded', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $facilityId, 'changes' => ['place' => $place] + $effects]);

            return $record;
        });
    }

    /** Undo a mistaken record. The patient is active again; what recording it cancelled stays cancelled. */
    public function reverse(Patient $patient, string $reason, User $actor): DeathRecord
    {
        return DB::transaction(function () use ($patient, $reason, $actor) {
            $patient = Patient::query()->whereKey($patient->id)->lockForUpdate()->firstOrFail();
            $record = DeathRecord::query()->where('patient_id', $patient->id)->whereNull('reversed_at')->lockForUpdate()->first();
            if (! $record || $patient->status !== 'deceased') {
                throw new ClinicalException('no_death_record', 'There is no standing death record for this patient.', 404);
            }
            if (\App\Modules\Clinical\Models\MortuaryCase::query()->where('death_record_id', $record->id)->where('status', 'released')->exists()) {
                throw new ClinicalException('already_released', 'The body has already been released to the family, so this death record cannot be reversed here.', 409);
            }
            \App\Modules\Clinical\Models\DeathCertificate::query()->where('death_record_id', $record->id)->whereNull('voided_at')
                ->update(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => 'Death record reversed: '.mb_substr($reason, 0, 400), 'active_key' => null]);
            foreach (\App\Modules\Clinical\Models\MortuaryCase::query()->where('death_record_id', $record->id)->where('status', 'received')->get() as $case) {
                $case->forceFill(['status' => 'cancelled', 'active_key' => null])->save();
                \App\Modules\Clinical\Models\MortuaryEvent::query()->create(['case_id' => $case->id, 'event' => 'cancelled', 'note' => 'Death record reversed', 'actor_user_id' => $actor->id, 'occurred_at' => now()]);
            }
            $record->forceFill(['reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => $reason, 'active_key' => null])->save();
            $patient->forceFill(['status' => 'active', 'deceased_at' => null])->save();
            $this->audit->record('patient.death_reversed', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $record->facility_id, 'justification' => $reason]);

            return $record;
        });
    }

    /** @return array<string, int> */
    private function closeOpenItems(Patient $patient, User $actor, array $context): array
    {
        $n = ['admissions_discharged' => 0, 'encounters_closed' => 0, 'ed_visits_closed' => 0, 'appointments_cancelled' => 0, 'operations_cancelled' => 0, 'waitlist_cancelled' => 0, 'prescriptions_cancelled' => 0];

        foreach (Admission::query()->where('patient_id', $patient->id)->where('status', 'admitted')->where('id', '!=', $context['admission_id'] ?? '')->pluck('id') as $id) {
            app(AdmissionService::class)->discharge($id, 'deceased', null, $actor);
            $n['admissions_discharged']++;
        }
        foreach (EdVisit::query()->where('patient_id', $patient->id)->whereIn('status', EmergencyService::OPEN)->where('id', '!=', $context['ed_visit_id'] ?? '')->pluck('id') as $id) {
            app(EmergencyService::class)->close($id, 'deceased', 'Patient death recorded', [], $actor);
            $n['ed_visits_closed']++;
        }
        foreach (Encounter::query()->where('patient_id', $patient->id)->where('status', 'open')->where('id', '!=', $context['encounter_id'] ?? '')->get() as $encounter) {
            app(EncounterService::class)->complete($encounter, 'deceased', null);
            $n['encounters_closed']++;
        }
        foreach (Appointment::query()->where('patient_id', $patient->id)->whereIn('status', ['requested', 'confirmed', 'checked_in'])->get() as $appointment) {
            app(AppointmentService::class)->cancel($appointment, $actor, 'Patient deceased');
            $n['appointments_cancelled']++;
        }
        foreach (SurgicalCase::query()->where('patient_id', $patient->id)->where('status', 'scheduled')->pluck('id') as $id) {
            app(TheatreService::class)->cancel($id, 'Patient deceased', $actor);        // one that has begun is finished by its team
            $n['operations_cancelled']++;
        }
        $n['waitlist_cancelled'] = WaitlistEntry::query()->where('patient_id', $patient->id)->whereIn('status', ['waiting', 'offered'])->update(['status' => 'cancelled']);
        foreach (Prescription::query()->where('patient_id', $patient->id)->whereIn('status', ['issued', 'verified'])->get() as $rx) {
            try {
                app(PrescriptionService::class)->cancel($rx, 'Patient deceased');
                $n['prescriptions_cancelled']++;
            } catch (ClinicalException) {
                // partly dispensed: it cannot be cancelled and is left as it is
            }
        }

        return $n;
    }
}
