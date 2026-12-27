<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Communication\Services\Notifier;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class EmergencyService
{
    public const OPEN = ['waiting_triage', 'waiting', 'in_treatment'];

    public const PRIORITY = ['red' => 1, 'orange' => 2, 'yellow' => 3, 'green' => 4, 'blue' => 5];

    public function __construct(private readonly TenantContext $tenant, private readonly NumberSequence $numbers, private readonly AdmissionService $admissions, private readonly EmergencyVisitRecord $record) {}

    /** Arrival never waits for identification: an unknown patient is registered with a description and identified later. */
    public function register(string $facilityId, ?string $patientId, ?string $tempLabel, string $mode, string $complaint, User $actor): EdVisit
    {
        if ($patientId === null && ($tempLabel === null || trim($tempLabel) === '')) {
            throw new OperationsException('identity_required', 'Give the patient, or a short description if they are not known yet.', 422);
        }

        return DB::transaction(function () use ($facilityId, $patientId, $tempLabel, $mode, $complaint, $actor) {
            $patientId && $this->notHereYet($patientId, $facilityId);
            $v = new EdVisit(['facility_id' => $facilityId, 'patient_id' => $patientId, 'temp_label' => $tempLabel, 'arrival_mode' => $mode, 'complaint' => $complaint, 'registered_by' => $actor->id]);
            $v->number = 'ED-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'ed_visit'), 6, '0', STR_PAD_LEFT);
            $v->status = 'waiting_triage';
            $v->arrived_at = now();
            $v->save();

            return $v->refresh();
        });
    }

    /**
     * An active patient without an open visit at this place: two entries for one person would split what is found and done between them. The record is
     * locked, so that two people writing the same arrival at once make one entry. Without a place only the record itself is checked.
     */
    private function notHereYet(string $patientId, ?string $facilityId): void
    {
        if (! Patient::query()->where('status', 'active')->whereKey($patientId)->lockForUpdate()->first()) {
            throw new OperationsException('patient_not_found', 'Patient not found or not active.', 404);
        }
        $here = $facilityId ? EdVisit::query()->where('patient_id', $patientId)->where('facility_id', $facilityId)->whereIn('status', self::OPEN)->first() : null;
        if ($here) {
            throw new OperationsException('already_here', "This patient is on the board already ({$here->number}).", 409, ['visit_id' => $here->id]);
        }
    }

    /** Every (re)assessment is kept; the visit carries the latest category. */
    public function triage(string $visitId, string $category, string $findings, User $actor, ?\DateTimeInterface $at = null): EdVisit
    {
        return DB::transaction(function () use ($visitId, $category, $findings, $actor, $at) {
            $v = $this->lockOpen($visitId);
            DB::table('ed_triage_assessments')->insert(['organization_id' => $this->tenant->requireId(), 'visit_id' => $v->id, 'category' => $category,
                'findings' => \Illuminate\Support\Facades\Crypt::encryptString($findings), 'assessed_by' => $actor->id, 'assessed_at' => $at ?? now()]);
            $worse = $category === 'red' && $v->triage_category !== 'red';
            $v->triage_category = $category;
            $v->triaged_at ??= $at ?? now();
            if ($v->status === 'waiting_triage') {
                $v->status = 'waiting';
            }
            $v->save();
            if ($worse && $v->status !== 'in_treatment') {
                DB::afterCommit(fn () => Notifier::safely(fn () => app(Notifier::class)->toPermission('clinical-notes.sign', $v->facility_id, 'emergency_red', 'Somebody needs a doctor immediately',
                    'Open Emergency to see who.', 'ed_visit', $v->id, $actor->id)));
            }

            return $v->refresh();
        });
    }

    public function startTreatment(string $visitId, string $clinicianMembershipId, User $actor): EdVisit
    {
        return DB::transaction(function () use ($visitId, $clinicianMembershipId) {
            $v = $this->lockOpen($visitId);
            if ($v->status === 'waiting_triage') {
                throw new OperationsException('triage_required', 'The patient must be triaged before treatment starts.', 409);
            }
            $this->admissions->assertStaffAtFacility($clinicianMembershipId, $v->facility_id, 'clinician');
            $v->status = 'in_treatment';
            $v->clinician_membership_id = $clinicianMembershipId;
            $v->treatment_started_at ??= now();
            $v->save();
            $this->record->seenBy($v);

            return $v->refresh();
        });
    }

    public function identify(string $visitId, string $patientId): EdVisit
    {
        return DB::transaction(function () use ($visitId, $patientId) {
            $v = EdVisit::query()->whereKey($visitId)->lockForUpdate()->firstOrFail();
            if ($v->patient_id !== null) {
                throw new OperationsException('already_identified', 'This visit already has a patient.', 409);
            }
            $this->notHereYet($patientId, in_array($v->status, self::OPEN, true) ? $v->facility_id : null);
            $v->patient_id = $patientId;
            $v->save();
            // A patient who died unidentified: now that we know who they were, the death is recorded on their record. If it was already
            // recorded some other way the link is still made and nothing is duplicated.
            if ($v->status === 'deceased' && $v->died_at !== null) {
                $certifier = \App\Models\User::query()->find($v->death_certified_by);
                if ($certifier) {
                    try {
                        app(\App\Modules\Clinical\Services\DeathService::class)->record(Patient::query()->findOrFail($patientId), $v->died_at, 'ed', $v->facility_id,
                            $v->cause_of_death, $certifier, ['ed_visit_id' => $v->id]);
                    } catch (\App\Modules\Clinical\Exceptions\ClinicalException $e) {
                        if ($e->errorCode !== 'already_deceased') {
                            throw $e;
                        }
                    }
                }
            }

            return $v->refresh();
        });
    }

    /** @param array{bed_id?:string, reason?:string, attending_membership_id?:?string} $admit */
    public function close(string $visitId, string $outcome, ?string $note, array $admit, User $actor): EdVisit
    {
        return DB::transaction(function () use ($visitId, $outcome, $note, $admit, $actor) {
            $v = $this->lockOpen($visitId);
            if ($outcome === 'lwbs' && $v->status === 'in_treatment') {
                throw new OperationsException('already_in_treatment', 'A patient who has been seen cannot be recorded as left without being seen.', 409);
            }
            if ($v->status !== 'in_treatment' && in_array($outcome, ['admitted', 'discharged', 'transferred'], true)) {
                throw new OperationsException('treatment_required', 'A clinician must start treatment (be recorded as seeing the patient) before this outcome.', 409);
            }
            if ($outcome === 'admitted') {
                if ($v->patient_id === null) {
                    throw new OperationsException('identity_required', 'Identify the patient before admitting them.', 409);
                }
                $this->admissions->admit($v->facility_id, $v->patient_id, $admit['bed_id'], 'emergency', $admit['reason'] ?? 'Admitted from the emergency department', $admit['attending_membership_id'] ?? null, $v->encounter_id, $v->id, $actor);
            }
            $v->status = $outcome;
            $v->closed_at = now();
            $v->disposition_note = $note;
            $v->save();
            $this->record->close($v);

            return $v->refresh();
        });
    }

    private function lockOpen(string $id): EdVisit
    {
        $v = EdVisit::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        if (! in_array($v->status, self::OPEN, true)) {
            throw new OperationsException('visit_closed', 'This emergency visit is already closed.', 409);
        }

        return $v;
    }
}
