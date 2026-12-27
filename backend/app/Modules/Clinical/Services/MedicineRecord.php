<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\MedicationAdministration;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Identity\Services\WitnessConfirmation;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a patient was really given, one entry per medicine per time. Entries are never changed or removed: a wrong one is replaced by a NEW entry that
 * points at it. Recording is never blocked by a missing second person, because the medicine has already been given and an unrecorded dose is the greater
 * danger; it then has to say why nobody could watch.
 */
class MedicineRecord
{
    public const PERMISSION = 'nursing.manage';

    public function __construct(private readonly WitnessConfirmation $witnesses, private readonly AuditLogger $audit) {}

    /**
     * @param  array{status: string, dose_given?: ?string, administered_at?: ?string, reason?: ?string, witness_membership_id?: ?string, witness_password?: ?string}  $data
     * @param  ?int  $seen  how many entries this medicine had on the screen the person was looking at. If there are more by now, a colleague (or the same
     *                      person, whose first attempt did arrive) has just recorded it: it is refused so that nobody gets a dose twice.
     */
    public function record(PrescriptionItem $item, array $data, User $by, ?int $seen = null): MedicationAdministration
    {
        $prescription = Prescription::query()->findOrFail($item->prescription_id);
        $witness = $this->witness($item, $prescription, $data, $by);

        return DB::transaction(function () use ($item, $prescription, $data, $by, $seen, $witness) {
            // One at a time per prescription: the state and the count below cannot change under us.
            $prescription = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
            // A dose from before the medicine was stopped can still be written down; nothing after that.
            $stopped = PrescriptionItem::query()->whereKey($item->id)->firstOrFail()->stopped_at;
            if ($stopped !== null && (! isset($data['administered_at']) || Carbon::parse($data['administered_at'])->gt($stopped))) {
                throw new ClinicalException('medicine_stopped', 'The doctor has stopped this medicine. Only a dose from before that can still be recorded, with its time.', 409, ['stopped_at' => $stopped->toIso8601String()]);
            }
            if ($stopped === null && in_array($prescription->status, ['cancelled', 'rejected'], true)) {
                throw new ClinicalException('prescription_not_active', "A {$prescription->status} prescription cannot be administered.", 409);
            }
            if ($seen !== null && MedicationAdministration::query()->where('prescription_item_id', $item->id)->count() !== $seen) {
                throw new ClinicalException('chart_changed', 'This medicine was recorded a moment ago. Look at the latest entry before you record it again.', 409);
            }

            return $this->write($item, $prescription, $data, $by, $witness, null);
        });
    }

    /** @param array{status: string, reason: string, dose_given?: ?string, administered_at?: ?string, witness_membership_id?: ?string, witness_password?: ?string} $data */
    public function correct(MedicationAdministration $original, array $data, User $by): MedicationAdministration
    {
        $item = PrescriptionItem::query()->findOrFail($original->prescription_item_id);
        $prescription = Prescription::query()->findOrFail($item->prescription_id);
        $witness = $this->witness($item, $prescription, $data, $by);
        try {
            return DB::transaction(function () use ($original, $item, $prescription, $data, $by, $witness) {
                // Serialise concurrent corrections of the same entry; a unique index on corrects_id is the backstop.
                MedicationAdministration::query()->whereKey($original->id)->lockForUpdate()->first();
                if (MedicationAdministration::query()->where('corrects_id', $original->id)->exists()) {
                    throw new ClinicalException('already_corrected', 'This entry has already been corrected.', 409);
                }

                return $this->write($item, $prescription, $data, $by, $witness, $original->id);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ClinicalException('already_corrected', 'This entry has already been corrected.', 409);
        }
    }

    private function write(PrescriptionItem $item, Prescription $prescription, array $data, User $by, ?User $witness, ?string $corrects): MedicationAdministration
    {
        return MedicationAdministration::query()->create([
            'prescription_item_id' => $item->id, 'patient_id' => $prescription->patient_id, 'status' => $data['status'],
            'dose_given' => $data['dose_given'] ?? null, 'administered_at' => isset($data['administered_at']) ? Carbon::parse($data['administered_at'])->utc() : now(),
            'administered_by' => $by->id, 'witnessed_by' => $witness?->id, 'reason' => $data['reason'] ?? null, 'corrects_id' => $corrects,
        ]);
    }

    /** Outside the transaction, so that a wrong password stays on the audit trail although nothing is recorded. */
    private function witness(PrescriptionItem $item, Prescription $prescription, array $data, User $by): ?User
    {
        if (empty($data['witness_membership_id'])) {
            if ($data['status'] === 'given' && trim((string) ($data['reason'] ?? '')) === '' && $this->isControlled($item)) {
                throw new ClinicalException('witness_or_reason', 'This is a controlled medicine: name the person who watched it being given, or write why nobody could.', 422);
            }

            return null;
        }
        [$witness, $problem] = $this->witnesses->confirm($data['witness_membership_id'], $data['witness_password'] ?? null, Encounter::query()->findOrFail($prescription->encounter_id)->facility_id, self::PERMISSION, $by);
        if ($problem === 'failed') {
            $this->audit->record('medicine.witness_failed', ['entity_type' => 'user', 'entity_id' => $witness->public_id, 'actor_user_id' => $by->id]);
        }

        return match ($problem) {
            null => $witness,
            'locked' => throw new ClinicalException('witness_locked', 'Too many failed witness confirmations. Try again later.', 429),
            'failed' => throw new ClinicalException('invalid_witness', 'The witness could not be confirmed.', 422),
            default => throw new ClinicalException('invalid_witness', 'The witness must be a different, active member of the nursing staff at this facility.', 422),
        };
    }

    private function isControlled(PrescriptionItem $item): bool
    {
        return $item->medication_id && Medication::query()->whereKey($item->medication_id)->where('is_controlled', true)->exists();
    }
}
