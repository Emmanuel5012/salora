<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Appointment;

class EncounterService
{
    public function start(array $data, User $actor, ?string $attendingMembershipId): Encounter
    {
        $patient = Patient::query()->findOrFail($data['patient_id']);
        if ($patient->status !== 'active') {
            throw new ClinicalException('patient_inactive', 'The patient record is not active.', 422);
        }

        if (! empty($data['appointment_id'])) {
            $appointment = Appointment::query()->findOrFail($data['appointment_id']);
            if ($appointment->patient_id !== $patient->id || $appointment->facility_id !== $data['facility_id']) {
                throw new ClinicalException('appointment_mismatch', 'The appointment belongs to a different patient or facility.', 422);
            }
        }

        $encounter = new Encounter(array_merge($data, [
            'attending_membership_id' => $attendingMembershipId, 'status' => 'open', 'started_at' => now(), 'created_by' => $actor->id,
        ]));
        $encounter->save();

        return $encounter;
    }

    public function complete(Encounter $encounter, string $disposition, ?string $followUp): Encounter
    {
        $this->assertOpen($encounter);
        $encounter->fill(['status' => 'completed', 'ended_at' => now(), 'disposition' => $disposition, 'follow_up_instructions' => $followUp])->save();

        return $encounter;
    }

    public function cancel(Encounter $encounter, string $reason): Encounter
    {
        $this->assertOpen($encounter);
        $encounter->fill(['status' => 'cancelled', 'ended_at' => now(), 'cancel_reason' => $reason])->save();

        return $encounter;
    }

    public function assertOpen(Encounter $encounter): void
    {
        if ($encounter->status !== 'open') {
            throw ClinicalException::encounterClosed();
        }
    }
}
