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
    public function issue(Encounter $encounter, array $items, User $prescriber, ?string $overrideReason, ?string $dispensingFacilityId = null): Prescription
    {
        $this->encounters->assertOpen($encounter);
        $conflicts = $this->allergies->conflictsForDrugs($encounter->patient_id, $this->drugsToScreen($items));
        if ($conflicts && ($overrideReason === null || mb_strlen(trim($overrideReason)) < self::OVERRIDE_MIN_LENGTH)) {
            throw new ClinicalException('allergy_conflict', 'A recorded allergy matches a prescribed medication. Review, or confirm with a clinical reason.', 409, ['conflicts' => $conflicts]);
        }

        return DB::transaction(function () use ($encounter, $items, $prescriber, $overrideReason, $conflicts, $dispensingFacilityId) {
            $prescription = new Prescription(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'prescriber_user_id' => $prescriber->id,
                'status' => 'issued', 'allergy_override_reason' => $conflicts ? $overrideReason : null, 'dispensing_facility_id' => $dispensingFacilityId]);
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
        return DB::transaction(function () use ($prescription, $reason) {
            // Lock first: a concurrent dispense takes the same lock, so cancel and dispense cannot interleave.
            $prescription = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();

            return $this->cancelLocked($prescription, $reason);
        });
    }

    private function cancelLocked(Prescription $prescription, string $reason): Prescription
    {
        // Once dispensing has started (or finished) a prescription can no longer be cancelled.
        if (! in_array($prescription->status, ['issued', 'verified'], true) || \App\Modules\Pharmacy\Models\DispensationItem::query()
            ->whereIn('prescription_item_id', $prescription->items()->select('id'))->exists()) {
            throw new ClinicalException('invalid_transition', "A {$prescription->status} prescription cannot be cancelled.", 422);
        }
        $prescription->fill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();

        return $prescription;
    }

    /** @return array<int, array{label: string, names: array<int, ?string>}> one entry per item, so same-named items cannot hide each other */
    private function drugsToScreen(array $items): array
    {
        $meds = \App\Modules\Pharmacy\Models\Medication::query()->with('ingredients')->whereIn('id', array_filter(array_column($items, 'medication_id')))->get()->keyBy('id');
        $drugs = [];
        foreach ($items as $item) {
            $m = $meds[$item['medication_id'] ?? null] ?? null;
            $drugs[] = ['label' => $item['medication_name'], 'names' => $m ? array_merge([$m->generic_name, $m->brand_name], $m->ingredients->pluck('name')->all()) : []];
        }

        return $drugs;
    }
}
