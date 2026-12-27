<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\EdVisit;
use Illuminate\Support\Facades\DB;

/**
 * The visit that notes, vital signs, prescriptions and requests from the emergency department are written on, as StayVisit does for a stay. It is opened
 * with the first of them, and it ends when the patient leaves the department: somebody closing it in between would leave the department with nowhere to write.
 */
class EmergencyVisitRecord
{
    private const ENDS = ['admitted' => 'admitted', 'discharged' => 'discharged', 'transferred' => 'referred', 'lwbs' => 'left_ama', 'deceased' => 'deceased'];

    public function __construct(private readonly EncounterService $encounters, private readonly AuditLogger $audit) {}

    public function open(string $edVisitId, User $by): Encounter
    {
        return DB::transaction(function () use ($edVisitId, $by) {
            $v = EdVisit::query()->whereKey($edVisitId)->lockForUpdate()->firstOrFail();        // two people writing at once share one visit
            if (! in_array($v->status, EmergencyService::OPEN, true)) {
                throw new OperationsException('visit_closed', 'This emergency visit is already closed.', 409);
            }
            if ($v->patient_id === null) {
                throw new OperationsException('identity_required', 'Say who the patient is first. Notes and orders belong to a patient record.', 409);
            }
            $open = $v->encounter_id ? Encounter::query()->where('status', 'open')->find($v->encounter_id) : null;
            if ($open) {
                return $open;
            }
            $visit = $this->encounters->start(['patient_id' => $v->patient_id, 'facility_id' => $v->facility_id, 'type' => 'emergency', 'chief_complaint' => $v->complaint], $by, $v->clinician_membership_id);
            $v->forceFill(['encounter_id' => $visit->id])->save();
            $this->audit->record('encounter.started', ['entity_type' => 'encounter', 'entity_id' => $visit->id, 'facility_id' => $visit->facility_id, 'changes' => ['ed_visit_id' => $v->id]]);

            return $visit;
        });
    }

    /** Whoever sees the patient is responsible for what is written, also when the visit was opened before anybody did. */
    public function seenBy(EdVisit $v): void
    {
        $visit = $v->encounter_id ? Encounter::query()->where('status', 'open')->find($v->encounter_id) : null;
        $visit?->fill(['attending_membership_id' => $v->clinician_membership_id])->save();
    }

    public function close(EdVisit $v): void
    {
        $visit = $v->encounter_id ? Encounter::query()->where('status', 'open')->find($v->encounter_id) : null;
        if ($visit) {
            $this->encounters->complete($visit, self::ENDS[$v->status] ?? 'discharged', null);
        }
    }

    /** True while the patient is in the emergency department: then the visit ends there, with the outcome, the bed or the time of death. */
    public static function holds(string $encounterId): bool
    {
        return EdVisit::query()->where('encounter_id', $encounterId)->whereIn('status', EmergencyService::OPEN)->exists();
    }
}
