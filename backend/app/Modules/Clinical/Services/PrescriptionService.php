<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use Illuminate\Support\Facades\DB;

class PrescriptionService
{
    public const OVERRIDE_MIN_LENGTH = 15;

    public function __construct(private readonly AllergyChecker $allergies, private readonly EncounterService $encounters, private readonly AuditLogger $audit) {}

    /**
     * Issue a prescription. A recorded-allergy match stops it (409) unless the prescriber gives a reason,
     * which is stored on the prescription and in the audit trail.
     */
    public function issue(Encounter $encounter, array $items, User $prescriber, ?string $overrideReason): Prescription
    {
        $this->encounters->assertOpen($encounter);
        $conflicts = $this->allergies->conflicts($encounter->patient_id, array_column($items, 'medication_name'));
        if ($conflicts && ($overrideReason === null || mb_strlen(trim($overrideReason)) < self::OVERRIDE_MIN_LENGTH)) {
            throw new ClinicalException('allergy_conflict', 'A recorded allergy matches a prescribed medication. Review, or confirm with a clinical reason.', 409, ['conflicts' => $conflicts]);
        }

        return DB::transaction(function () use ($encounter, $items, $prescriber, $overrideReason, $conflicts) {
            $prescription = new Prescription(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'prescriber_user_id' => $prescriber->id,
                'status' => 'issued', 'allergy_override_reason' => $conflicts ? $overrideReason : null]);
            $prescription->save();
            foreach ($items as $item) {
                $prescription->items()->create($item);
            }
            if ($conflicts) {
                $this->audit->record('prescription.allergy_override', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
                    'facility_id' => $encounter->facility_id, 'justification' => $overrideReason, 'changes' => ['conflict_count' => count($conflicts), 'max_severity' => collect($conflicts)->pluck('severity')->first()]]);
            }

            return $prescription;
        });
    }

    public function cancel(Prescription $prescription, string $reason): Prescription
    {
        if ($prescription->status !== 'issued') {
            throw new ClinicalException('invalid_transition', "A {$prescription->status} prescription cannot be cancelled.", 422);
        }
        $prescription->fill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();

        return $prescription;
    }
}
