<?php

namespace App\Modules\Sync\Services;

use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\QueueEntry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Writes the change feed. A change is recorded inside the same transaction as the change itself (it is driven by model
 * events), so the feed cannot miss one. Payloads are allow-listed snapshots, encrypted at rest.
 */
class SyncRecorder
{
    /** @var array<string,bool> */
    private static array $enabled = [];

    public function __construct(private readonly TenantContext $tenant) {}

    private function enabled(): bool
    {
        $org = $this->tenant->id();
        if ($org === null) {
            return false;
        }

        return self::$enabled[$org] ??= (bool) \App\Modules\Platform\Models\Organization::query()->find($org)?->hasModule('sync');
    }

    public static function forgetCache(): void
    {
        self::$enabled = [];
    }

    public function patient(Patient $p, ?string $facilityId = null): void
    {
        $facilityId ??= $p->registered_facility_id;
        if (! $facilityId || ! $this->enabled()) {
            return;
        }
        $allergies = DB::table('patient_allergies')->where('organization_id', $p->organization_id)->where('patient_id', $p->id)->where('status', 'active')->get(['allergen', 'severity'])
            ->map(fn ($a) => ['allergen' => $a->allergen, 'severity' => $a->severity])->all();
        $this->write($facilityId, 'patient', $p->id, [
            'id' => $p->id, 'mrn' => $p->mrn, 'first_name' => $p->first_name, 'middle_name' => $p->middle_name, 'last_name' => $p->last_name,
            'date_of_birth' => $p->date_of_birth?->format('Y-m-d'), 'sex' => $p->sex, 'status' => $p->status, 'allergies' => $allergies,
        ]);
    }

    public function vital(VitalSign $v): void
    {
        if (! $this->enabled()) {
            return;
        }
        $facilityId = DB::table('encounters')->where('organization_id', $v->organization_id)->where('id', $v->encounter_id)->value('facility_id');
        if (! $facilityId) {
            return;
        }
        $this->write($facilityId, 'vital_sign', $v->id, ['id' => $v->id, 'patient_id' => $v->patient_id, 'encounter_id' => $v->encounter_id, 'recorded_at' => $v->recorded_at?->toIso8601String(),
            'temperature_c' => $v->temperature_c, 'pulse_bpm' => $v->pulse_bpm, 'respiratory_rate' => $v->respiratory_rate, 'systolic_mmhg' => $v->systolic_mmhg, 'diastolic_mmhg' => $v->diastolic_mmhg,
            'spo2_percent' => $v->spo2_percent, 'weight_kg' => $v->weight_kg, 'height_cm' => $v->height_cm, 'glucose_mmol_l' => $v->glucose_mmol_l, 'pain_score' => $v->pain_score, 'entered_in_error' => (bool) $v->entered_in_error]);
        if ($p = Patient::query()->find($v->patient_id)) {
            $this->patient($p, $facilityId);       // the patient card must be on the device that holds their vitals
        }
    }

    public function queueEntry(QueueEntry $e): void
    {
        if (! $this->enabled()) {
            return;
        }
        $facilityId = DB::table('queues')->where('organization_id', $e->organization_id)->where('id', $e->queue_id)->value('facility_id');
        if (! $facilityId) {
            return;
        }
        $this->write($facilityId, 'queue_entry', $e->id, ['id' => $e->id, 'queue_id' => $e->queue_id, 'patient_id' => $e->patient_id, 'appointment_id' => $e->appointment_id,
            'queue_date' => (string) $e->queue_date, 'ticket_number' => $e->ticket_number, 'priority' => $e->priority, 'status' => $e->status]);
        if ($p = Patient::query()->find($e->patient_id)) {
            $this->patient($p, $facilityId);
        }
    }

    public function appointment(Appointment $a): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->write($a->facility_id, 'appointment', $a->id, ['id' => $a->id, 'patient_id' => $a->patient_id, 'facility_id' => $a->facility_id, 'type' => $a->type, 'status' => $a->status,
            'starts_at' => $a->starts_at?->toIso8601String(), 'ends_at' => $a->ends_at?->toIso8601String(), 'checked_in_at' => $a->checked_in_at?->toIso8601String()]);
        if ($p = Patient::query()->find($a->patient_id)) {
            $this->patient($p, $a->facility_id);
        }
    }

    private function write(string $facilityId, string $type, string $id, array $payload): void
    {
        DB::table('sync_changes')->insert(['organization_id' => $this->tenant->requireId(), 'facility_id' => $facilityId, 'entity_type' => $type, 'entity_id' => $id, 'op' => 'upsert',
            'payload' => Crypt::encryptString(json_encode($payload)), 'created_at' => now()]);
    }
}
