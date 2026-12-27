<?php

namespace App\Modules\Sync\Services;

use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Models\QueueEntry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Writes the change feed and builds the allow-listed snapshots (the same builders serve the initial snapshot). A change is recorded
 * inside the same transaction as the change itself (it is driven by model events), so the feed cannot miss one. Payloads are encrypted at rest.
 */
class SyncRecorder
{
    /** @var array<string,bool> only positive answers are cached, so enabling the module later takes effect without a restart */
    private static array $enabled = [];

    public function __construct(private readonly TenantContext $tenant) {}

    private static bool $quiet = false;

    /** Work that no phone needs to hear about, such as demo records of weeks ago: what is written meanwhile is left out of the feed. */
    public static function quietly(callable $work): mixed
    {
        [$before, self::$quiet] = [self::$quiet, true];
        try {
            return $work();
        } finally {
            self::$quiet = $before;
        }
    }

    private function enabled(): bool
    {
        $org = $this->tenant->id();
        if ($org === null || self::$quiet) {
            return false;
        }
        if (isset(self::$enabled[$org])) {
            return true;
        }
        $on = (bool) \App\Modules\Platform\Models\Organization::query()->find($org)?->hasModule('sync');
        $on && self::$enabled[$org] = true;

        return $on;
    }

    public static function forgetCache(): void
    {
        self::$enabled = [];
    }

    // ---------------------------------------------------------------- payload builders (the allow-lists)

    public function patientPayload(Patient $p): array
    {
        $allergies = \App\Modules\Patients\Models\PatientAllergy::query()->where('patient_id', $p->id)->where('status', 'active')->get(['allergen', 'severity'])->map(fn ($a) => ['allergen' => $a->allergen, 'severity' => $a->severity])->all();

        return ['id' => $p->id, 'mrn' => $p->mrn, 'first_name' => $p->first_name, 'middle_name' => $p->middle_name, 'last_name' => $p->last_name,
            'date_of_birth' => $p->date_of_birth?->format('Y-m-d'), 'sex' => $p->sex, 'status' => $p->status, 'allergies' => $allergies];
    }

    public function vitalPayload(VitalSign $v): array
    {
        return ['id' => $v->id, 'patient_id' => $v->patient_id, 'encounter_id' => $v->encounter_id, 'recorded_at' => $v->recorded_at?->toIso8601String(),
            'temperature_c' => $v->temperature_c, 'pulse_bpm' => $v->pulse_bpm, 'respiratory_rate' => $v->respiratory_rate, 'systolic_mmhg' => $v->systolic_mmhg, 'diastolic_mmhg' => $v->diastolic_mmhg,
            'spo2_percent' => $v->spo2_percent, 'weight_kg' => $v->weight_kg, 'height_cm' => $v->height_cm, 'glucose_mmol_l' => $v->glucose_mmol_l, 'pain_score' => $v->pain_score, 'entered_in_error' => (bool) $v->entered_in_error];
    }

    public function encounterPayload(Encounter $e): array
    {
        return ['id' => $e->id, 'patient_id' => $e->patient_id, 'facility_id' => $e->facility_id, 'type' => $e->type, 'status' => $e->status, 'started_at' => $e->started_at?->toIso8601String()];
    }

    public function queueEntryPayload(QueueEntry $e): array
    {
        return ['id' => $e->id, 'queue_id' => $e->queue_id, 'patient_id' => $e->patient_id, 'appointment_id' => $e->appointment_id, 'queue_date' => (string) $e->queue_date,
            'ticket_number' => $e->ticket_number, 'priority' => $e->priority, 'status' => $e->status];
    }

    /** A queue is what an offline check-in must name; only its identity and state go to the device. */
    public function queuePayload(Queue $q): array
    {
        // On creation the model does not yet hold the status the database defaults (it is only set when the row is read back), so a payload
        // built from the in-memory model would say "no status" and a device would treat the queue as closed. Read it from the row.
        $status = $q->status ?? DB::table('queues')->where('organization_id', $q->organization_id)->where('id', $q->id)->value('status') ?? 'open';

        return ['id' => $q->id, 'facility_id' => $q->facility_id, 'name' => $q->name, 'status' => $status];
    }

    public function appointmentPayload(Appointment $a): array
    {
        return ['id' => $a->id, 'patient_id' => $a->patient_id, 'facility_id' => $a->facility_id, 'type' => $a->type, 'status' => $a->status,
            'starts_at' => $a->starts_at?->toIso8601String(), 'ends_at' => $a->ends_at?->toIso8601String(), 'checked_in_at' => $a->checked_in_at?->toIso8601String()];
    }

    // ---------------------------------------------------------------- recording

    /** A patient change goes to EVERY facility that currently holds the patient (registered there, or has activity there). */
    public function patient(Patient $p, ?string $onlyFacility = null): void
    {
        if (! $this->enabled()) {
            return;
        }
        $payload = null;
        foreach ($onlyFacility ? [$onlyFacility] : $this->facilitiesHolding($p) as $facilityId) {
            $this->write($facilityId, 'patient', $p->id, $payload ??= $this->patientPayload($p));
        }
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
        $this->write($facilityId, 'vital_sign', $v->id, $this->vitalPayload($v));
        if ($p = Patient::query()->find($v->patient_id)) {
            $this->patient($p, $facilityId);       // the patient card must be on the device that holds their vitals
        }
    }

    public function encounter(Encounter $e): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->write($e->facility_id, 'encounter', $e->id, $this->encounterPayload($e));
        if ($p = Patient::query()->find($e->patient_id)) {
            $this->patient($p, $e->facility_id);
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
        $this->write($facilityId, 'queue_entry', $e->id, $this->queueEntryPayload($e));
        if ($p = Patient::query()->find($e->patient_id)) {
            $this->patient($p, $facilityId);
        }
    }

    public function queue(Queue $q): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->write($q->facility_id, 'queue', $q->id, $this->queuePayload($q));
    }

    public function appointment(Appointment $a): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->write($a->facility_id, 'appointment', $a->id, $this->appointmentPayload($a));
        if ($p = Patient::query()->find($a->patient_id)) {
            $this->patient($p, $a->facility_id);
        }
    }

    /** @return array<int,string> */
    public function facilitiesHolding(Patient $p): array
    {
        $org = $p->organization_id;
        $today = now()->format('Y-m-d');
        $ids = collect([$p->registered_facility_id])
            ->merge(DB::table('queue_entries as e')->join('queues as q', 'q.id', '=', 'e.queue_id')->where('e.organization_id', $org)->where('e.patient_id', $p->id)->where('e.queue_date', $today)->pluck('q.facility_id'))
            ->merge(DB::table('appointments')->where('organization_id', $org)->where('patient_id', $p->id)->whereBetween('starts_at', [now()->subHours(12), now()->addDay()])->where('status', '<>', 'cancelled')->pluck('facility_id'))
            ->merge(DB::table('admissions')->where('organization_id', $org)->where('patient_id', $p->id)->where('status', 'admitted')->pluck('facility_id'))
            ->merge(DB::table('ed_visits')->where('organization_id', $org)->where('patient_id', $p->id)->whereIn('status', ['waiting_triage', 'waiting', 'in_treatment'])->pluck('facility_id'))
            ->merge(DB::table('encounters')->where('organization_id', $org)->where('patient_id', $p->id)->where('status', 'open')->pluck('facility_id'));

        return $ids->filter()->unique()->values()->all();
    }

    private function write(string $facilityId, string $type, string $id, array $payload): void
    {
        DB::table('sync_changes')->insert(['organization_id' => $this->tenant->requireId(), 'facility_id' => $facilityId, 'entity_type' => $type, 'entity_id' => $id, 'op' => 'upsert',
            'payload' => Crypt::encryptString(json_encode($payload)), 'created_at' => now()]);
    }
}
