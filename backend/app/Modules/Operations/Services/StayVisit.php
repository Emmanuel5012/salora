<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\Admission;
use Illuminate\Support\Facades\DB;

/**
 * The visit that a stay's orders are written on. The one that led to the admission is usually closed by the time the patient is in a bed ("completed:
 * admitted"), so the ward gets its own: started with the first order, closed with the discharge.
 */
class StayVisit
{
    private const ENDS = ['referred' => 'referred', 'lama' => 'left_ama', 'absconded' => 'left_ama', 'deceased' => 'deceased'];

    public function __construct(private readonly EncounterService $encounters, private readonly AuditLogger $audit) {}

    /** The open visit of this stay; a new one when none is open. */
    public function open(string $admissionId, User $by, ?string $membershipId): Encounter
    {
        return DB::transaction(function () use ($admissionId, $by, $membershipId) {
            $stay = Admission::query()->whereKey($admissionId)->lockForUpdate()->firstOrFail();        // two doctors ordering at once share one visit
            if ($stay->status !== 'admitted') {
                throw new OperationsException('not_admitted', 'This stay has ended. Start a visit to order something.', 409);
            }
            $open = Encounter::query()->whereIn('id', array_filter([$stay->encounter_id, $stay->ward_encounter_id]))->where('status', 'open')->first();
            if ($open) {
                return $open;
            }
            $visit = $this->encounters->start(['patient_id' => $stay->patient_id, 'facility_id' => $stay->facility_id, 'type' => 'inpatient', 'chief_complaint' => $stay->reason], $by, $stay->attending_membership_id ?? $membershipId);
            $stay->forceFill(['ward_encounter_id' => $visit->id])->save();
            $this->audit->record('encounter.started', ['entity_type' => 'encounter', 'entity_id' => $visit->id, 'facility_id' => $visit->facility_id, 'changes' => ['admission_id' => $stay->id]]);

            return $visit;
        });
    }

    /** Closes the visit this class started. A visit a doctor started stays the doctor's to close. */
    public function close(Admission $stay): void
    {
        $visit = $stay->ward_encounter_id ? Encounter::query()->where('status', 'open')->find($stay->ward_encounter_id) : null;
        if ($visit) {
            $this->encounters->complete($visit, self::ENDS[$stay->discharge_type] ?? 'discharged', null);
        }
    }
}
