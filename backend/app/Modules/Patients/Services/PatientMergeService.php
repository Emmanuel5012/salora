<?php

namespace App\Modules\Patients\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientMergeHistory;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Merges a duplicate ("source") patient into the surviving record ("target"). Nothing is deleted:
 * rows are re-pointed, the source is marked `merged`, and the ids of every moved row are stored so the
 * merge can be reviewed or reversed.
 */
class PatientMergeService
{
    /** Tables whose rows carry patient_id and move with the merge. */
    public const MOVED_TABLES = [
        'patient_contacts', 'patient_addresses', 'patient_guardians', 'patient_consents', 'patient_allergies',
        'patient_conditions', 'patient_alerts', 'patient_documents', 'appointments', 'queue_entries', 'appointment_waitlist', 'patient_account_links',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function merge(Patient $source, Patient $target, User $actor, string $reason): PatientMergeHistory
    {
        if ($source->id === $target->id) {
            throw new InvalidArgumentException('A patient cannot be merged into itself.');
        }
        if ($source->status === 'merged' || $target->status === 'merged') {
            throw new InvalidArgumentException('Merged patients cannot take part in another merge.');
        }

        return DB::transaction(function () use ($source, $target, $actor, $reason) {
            $moved = [];
            foreach (self::MOVED_TABLES as $table) {
                $ids = DB::table($table)->where('organization_id', $source->organization_id)->where('patient_id', $source->id)->pluck('id')->all();
                if ($ids) {
                    DB::table($table)->whereIn('id', $ids)->update(['patient_id' => $target->id]);
                    $moved[$table] = $ids;
                }
            }

            // Identifiers are unique per organization: move only those the target does not already hold.
            $targetHashes = DB::table('patient_identifiers')->where('patient_id', $target->id)->pluck('value_hash')->all();
            $identifierIds = DB::table('patient_identifiers')->where('patient_id', $source->id)
                ->whereNotIn('value_hash', $targetHashes)->pluck('id')->all();
            if ($identifierIds) {
                DB::table('patient_identifiers')->whereIn('id', $identifierIds)->update(['patient_id' => $target->id]);
                $moved['patient_identifiers'] = $identifierIds;
            }

            $source->forceFill(['status' => 'merged', 'merged_into_id' => $target->id])->save();
            if ($target->phone_hash === null && $source->phone_hash !== null) {
                $target->forceFill(['phone_hash' => $source->phone_hash])->save();
            }

            $history = new PatientMergeHistory([
                'source_patient_id' => $source->id, 'target_patient_id' => $target->id, 'merged_by' => $actor->id,
                'reason' => $reason, 'moved' => $moved, 'merged_at' => now(),
            ]);
            $history->save();

            $this->audit->record('patient.merged', [
                'entity_type' => 'patient', 'entity_id' => $target->id, 'justification' => $reason,
                'changes' => ['source_patient_id' => $source->id, 'moved_counts' => array_map('count', $moved), 'merge_history_id' => $history->id],
            ]);

            return $history;
        });
    }
}
