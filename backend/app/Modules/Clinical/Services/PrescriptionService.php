<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class PrescriptionService
{
    public const OVERRIDE_MIN_LENGTH = 15;

    /** Course length assumed for an item with no duration when deciding whether the patient is still on it (same assumption the pharmacy uses). */
    private const DEFAULT_COURSE_DAYS = 30;

    public function __construct(
        private readonly AllergyChecker $allergies,
        private readonly EncounterService $encounters,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
        private readonly NumberSequence $numbers,
    ) {}

    /**
     * Issue a prescription. Two checks can stop it with 409 unless the prescriber gives a clinical reason (stored on the prescription and audited):
     * a recorded-allergy match, and a medicine the patient is already on (duplicate therapy). The same medicine twice inside one prescription is always refused.
     */
    public function issue(Encounter $encounter, array $items, User $prescriber, ?string $overrideReason, ?string $dispensingFacilityId = null, ?string $duplicateOverrideReason = null, ?string $replaces = null): Prescription
    {
        $this->encounters->assertOpen($encounter);
        $this->assertNoRepeatedItem($items);
        $conflicts = $this->allergies->conflictsForDrugs($encounter->patient_id, $this->drugsToScreen($items));
        if ($conflicts && ! $this->hasReason($overrideReason)) {
            throw new ClinicalException('allergy_conflict', 'A recorded allergy matches a prescribed medication. Review, or confirm with a clinical reason.', 409, ['conflicts' => $conflicts]);
        }
        $duplicates = $this->duplicateTherapy($encounter->patient_id, $items);
        if ($duplicates && ! $this->hasReason($duplicateOverrideReason)) {
            throw new ClinicalException('duplicate_therapy', 'The patient already has a current prescription for a medicine on this one. Review, or confirm with a clinical reason.', 409, ['duplicates' => $duplicates]);
        }

        return DB::transaction(function () use ($encounter, $items, $prescriber, $overrideReason, $conflicts, $dispensingFacilityId, $duplicates, $duplicateOverrideReason, $replaces) {
            $prescription = new Prescription(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'prescriber_user_id' => $prescriber->id,
                'status' => 'issued', 'allergy_override_reason' => $conflicts ? $overrideReason : null, 'dispensing_facility_id' => $dispensingFacilityId,
                'prescription_number' => 'RX-'.str_pad((string) $this->numbers->next($this->tenant->requireId(), 'prescription'), 6, '0', STR_PAD_LEFT),
                'valid_until' => now()->addDays(max(1, (int) config('salora.prescribing.validity_days', 30))),
                'duplicate_override_reason' => $duplicates ? $duplicateOverrideReason : null, 'replaces_prescription_id' => $replaces]);
            $prescription->save();
            foreach ($items as $item) {
                $prescription->items()->create($item);
            }
            if ($conflicts) {
                $this->audit->record('prescription.allergy_override', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
                    'facility_id' => $encounter->facility_id, 'justification' => $overrideReason, 'changes' => ['conflict_count' => count($conflicts), 'max_severity' => collect($conflicts)->pluck('severity')->first()]]);
            }
            if ($duplicates) {
                $this->audit->record('prescription.duplicate_override', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
                    'facility_id' => $encounter->facility_id, 'justification' => $duplicateOverrideReason, 'changes' => ['duplicate_count' => count($duplicates)]]);
            }

            return $prescription;
        });
    }

    /**
     * Replace a prescription: the original is cancelled (refused once dispensing has started) and a new one is issued in the same transaction,
     * linked to it. Nothing is changed in place, so the original stays on record exactly as it was issued.
     */
    public function revise(Prescription $original, array $items, User $prescriber, string $reason, ?string $overrideReason, ?string $dispensingFacilityId, ?string $duplicateOverrideReason): Prescription
    {
        return DB::transaction(function () use ($original, $items, $prescriber, $reason, $overrideReason, $dispensingFacilityId, $duplicateOverrideReason) {
            $original = Prescription::query()->whereKey($original->id)->lockForUpdate()->firstOrFail();
            $encounter = Encounter::query()->findOrFail($original->encounter_id);
            $this->encounters->assertOpen($encounter);
            $this->cancelLocked($original, 'Revised: '.$reason);   // from here the original no longer counts as current therapy

            return $this->issue($encounter, $items, $prescriber, $overrideReason, $dispensingFacilityId, $duplicateOverrideReason, $original->id);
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
        $prescription->fill(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 500)])->save();

        return $prescription;
    }

    private function hasReason(?string $reason): bool
    {
        return $reason !== null && mb_strlen(trim($reason)) >= self::OVERRIDE_MIN_LENGTH;
    }

    private function key(array $item): string
    {
        return ! empty($item['medication_id']) ? 'id:'.$item['medication_id'] : 'name:'.mb_strtolower(trim($item['medication_name']));
    }

    /** The same medicine twice on one prescription is a typing slip, not a clinical decision, so there is no override. */
    private function assertNoRepeatedItem(array $items): void
    {
        $seen = [];
        foreach ($items as $item) {
            $k = $this->key($item);
            if (isset($seen[$k])) {
                throw new ClinicalException('duplicate_item', "'{$item['medication_name']}' is listed twice on this prescription.", 422);
            }
            $seen[$k] = true;
        }
    }

    /**
     * Medicines on the new prescription that the patient still has on another current prescription (issued, verified or already dispensed, inside its course).
     * Matching is by formulary medicine or by identical name; it does not know brands, generics or drug classes of free-text entries.
     *
     * @return array<int, array{medication: string, prescription_number: ?string, prescribed_at: string}>
     */
    private function duplicateTherapy(string $patientId, array $items): array
    {
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$this->key($item)] = $item['medication_name'];
        }
        $found = [];
        $current = Prescription::query()->where('patient_id', $patientId)->whereIn('status', ['issued', 'verified', 'completed'])->with('items')->get();
        foreach ($current as $rx) {
            foreach ($rx->items as $existing) {
                $courseEnds = $rx->created_at->copy()->addDays($existing->duration_days ?: self::DEFAULT_COURSE_DAYS);
                if ($courseEnds->isPast()) {
                    continue;
                }
                $keys = ['name:'.mb_strtolower(trim($existing->medication_name))];
                if ($existing->medication_id) {
                    $keys[] = 'id:'.$existing->medication_id;
                }
                foreach ($keys as $k) {
                    if (isset($wanted[$k])) {
                        $found[] = ['medication' => $wanted[$k], 'prescription_number' => $rx->prescription_number, 'prescribed_at' => $rx->created_at->toIso8601String()];
                        break;
                    }
                }
            }
        }

        return $found;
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
