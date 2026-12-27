<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Bed;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A bed is taken by ONE conditional UPDATE (available -> occupied), so two simultaneous admissions can never
 * share a bed; a unique "active_key" (the patient id while admitted) stops a patient holding two beds.
 * Bed history is an append-only event log.
 */
class AdmissionService
{
    public function __construct(private readonly TenantContext $tenant, private readonly NumberSequence $numbers) {}

    /** The person must be an active member of this organization with access to the facility. */
    public function assertStaffAtFacility(?string $membershipId, string $facilityId, string $label = 'staff member'): void
    {
        if ($membershipId === null) {
            return;
        }
        $m = OrganizationMembership::query()->where('status', 'active')->find($membershipId);
        if (! $m || ! $m->canAccessFacility($facilityId)) {
            throw new OperationsException('invalid_staff', "The {$label} is not an active member of staff at this facility.", 422);
        }
    }

    public function admit(string $facilityId, string $patientId, string $bedId, string $source, string $reason, ?string $attendingId, ?string $encounterId, ?string $edVisitId, User $actor): Admission
    {
        $this->assertStaffAtFacility($attendingId, $facilityId, 'attending clinician');

        return DB::transaction(function () use ($facilityId, $patientId, $bedId, $source, $reason, $attendingId, $encounterId, $edVisitId, $actor) {
            $patient = Patient::query()->where('status', 'active')->find($patientId);
            if (! $patient) {
                throw new OperationsException('patient_not_found', 'Patient not found or not active.', 404);
            }
            $bed = Bed::query()->findOrFail($bedId);
            if ($bed->facility_id !== $facilityId) {
                throw new OperationsException('wrong_facility', 'That bed is at a different facility.', 422);
            }
            if ($encounterId !== null && ! DB::table('encounters')->where('organization_id', $this->tenant->requireId())->where('id', $encounterId)->where('patient_id', $patientId)->where('facility_id', $facilityId)->exists()) {
                throw new OperationsException('encounter_mismatch', 'That encounter does not belong to this patient at this facility.', 422);
            }
            $this->takeBed($bed);
            try {
                $admission = new Admission(['facility_id' => $facilityId, 'patient_id' => $patientId, 'encounter_id' => $encounterId, 'ed_visit_id' => $edVisitId, 'ward_id' => $bed->ward_id,
                    'bed_id' => $bed->id, 'attending_membership_id' => $attendingId, 'source' => $source, 'reason' => $reason]);
                $admission->number = 'ADM-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'admission'), 6, '0', STR_PAD_LEFT);
                $admission->status = 'admitted';
                $admission->admitted_at = now();
                $admission->admitted_by = $actor->id;
                $admission->active_key = $patientId;
                $admission->save();
            } catch (UniqueConstraintViolationException $e) {
                if (! str_contains($e->getMessage(), 'active')) {
                    throw new OperationsException('number_clash', 'Please try again.', 409);
                }
                throw new OperationsException('already_admitted', 'This patient is already admitted.', 409);
            }
            $this->event($admission->id, $bed->id, 'assigned', $actor);

            return $admission->refresh();
        });
    }

    public function transfer(string $admissionId, string $newBedId, User $actor): Admission
    {
        return DB::transaction(function () use ($admissionId, $newBedId, $actor) {
            $admission = $this->lockActive($admissionId);
            if ($admission->bed_id === $newBedId) {
                throw new OperationsException('same_bed', 'The patient is already in that bed.', 422);
            }
            $bed = Bed::query()->findOrFail($newBedId);
            if ($bed->facility_id !== $admission->facility_id) {
                throw new OperationsException('wrong_facility', 'That bed is at a different facility.', 422);
            }
            $this->takeBed($bed);
            app(BedDayService::class)->accrue($admission);           // days so far are charged at the old ward's rate
            $this->releaseBed($admission->bed_id);
            $this->event($admission->id, $admission->bed_id, 'vacated', $actor);
            $admission->bed_id = $bed->id;
            $admission->ward_id = $bed->ward_id;
            $admission->save();
            $this->event($admission->id, $bed->id, 'assigned', $actor);

            return $admission->refresh();
        });
    }

    public function discharge(string $admissionId, string $type, ?string $summary, User $actor): Admission
    {
        return DB::transaction(function () use ($admissionId, $type, $summary, $actor) {
            $admission = $this->lockActive($admissionId);
            $this->releaseBed($admission->bed_id);
            $this->event($admission->id, $admission->bed_id, 'vacated', $actor);
            $admission->status = 'discharged';
            $admission->discharge_type = $type;
            $admission->discharge_summary = $summary;
            $admission->discharged_at = now();
            $admission->discharged_by = $actor->id;
            $admission->active_key = null;
            $admission->save();
            app(BedDayService::class)->accrue($admission);
            app(StayVisit::class)->close($admission);

            return $admission->refresh();
        });
    }

    /** Housekeeping and maintenance. An occupied bed is changed only by discharging or transferring the patient. */
    public function setBedStatus(string $bedId, string $to, ?string $note): Bed
    {
        return DB::transaction(function () use ($bedId, $to, $note) {
            $bed = Bed::query()->whereKey($bedId)->lockForUpdate()->firstOrFail();
            $allowed = ['cleaning' => ['available', 'out_of_service'], 'available' => ['out_of_service'], 'out_of_service' => ['available']];
            if (! in_array($to, $allowed[$bed->status] ?? [], true)) {
                throw new OperationsException('invalid_bed_transition', "A {$bed->status} bed cannot be set to {$to}.", 409);
            }
            $bed->status = $to;
            $bed->status_note = $to === 'out_of_service' ? $note : null;
            $bed->save();

            return $bed->refresh();
        });
    }

    private function takeBed(Bed $bed): void
    {
        if (! \App\Modules\Operations\Models\Ward::query()->where('is_active', true)->whereKey($bed->ward_id)->exists()) {
            throw new OperationsException('ward_inactive', 'That ward is closed.', 422);
        }
        $taken = Bed::query()->whereKey($bed->id)->where('status', 'available')->update(['status' => 'occupied', 'updated_at' => now()]);
        if ($taken !== 1) {
            throw new OperationsException('bed_unavailable', 'That bed is not available.', 409);
        }
    }

    private function releaseBed(string $bedId): void
    {
        Bed::query()->whereKey($bedId)->where('status', 'occupied')->update(['status' => 'cleaning', 'updated_at' => now()]);
    }

    private function lockActive(string $id): Admission
    {
        $a = Admission::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        if ($a->status !== 'admitted') {
            throw new OperationsException('not_admitted', 'This admission is already closed.', 409);
        }

        return $a;
    }

    private function event(string $admissionId, string $bedId, string $event, User $actor): void
    {
        DB::table('bed_events')->insert(['organization_id' => $this->tenant->requireId(), 'admission_id' => $admissionId, 'bed_id' => $bedId, 'event' => $event, 'actor_id' => $actor->id, 'occurred_at' => now()]);
    }
}
