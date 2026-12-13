<?php

namespace App\Modules\Sync\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Patients\Exceptions\PossibleDuplicates;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Scheduling\Exceptions\SchedulingException;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Services\AppointmentService;
use App\Modules\Sync\Models\SyncConflict;
use App\Modules\Sync\Models\SyncDevice;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Applies a device's queued changes. Each mutation is independent, idempotent (client_mutation_id), and executed by the SAME
 * services and permission checks as the online API; this class only batches, records and classifies the outcome:
 *   applied   done;            duplicate  already done earlier (the original result is returned);
 *   conflict  the server's state forbids it: stored (atomically) for a person to review, never dropped or forced;
 *   rejected  invalid or not permitted: will never succeed as sent (kept, encrypted, for review);
 *   retry     a transient failure (deadlock, race): NOT recorded, so the device sends the same id again and it runs again.
 */
class SyncMutationService
{
    public const TYPES = ['vital.record', 'patient.register', 'appointment.check_in'];

    private const SAFE_CODES = ['unknown_type', 'not_found', 'queue_facility_mismatch', 'outside_device_scope'];

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    /** @return array<int, array<string,mixed>> */
    public function process(SyncDevice $device, User $user, array $facilityIds, array $mutations, bool $stale): array
    {
        $results = [];
        foreach ($mutations as $m) {
            $results[] = $this->one($device, $user, $facilityIds, $m, $stale);
        }
        $count = fn (string $s) => count(array_filter($results, fn ($r) => $r['status'] === $s));
        $this->audit->record('sync.mutations.processed', ['entity_type' => 'sync_device', 'entity_id' => $device->id,
            'changes' => ['applied' => $count('applied'), 'duplicate' => $count('duplicate'), 'conflict' => $count('conflict'), 'rejected' => $count('rejected'), 'retry' => $count('retry')]]);

        return $results;
    }

    private function one(SyncDevice $device, User $user, array $facilityIds, array $m, bool $stale): array
    {
        $id = (string) $m['client_mutation_id'];
        $org = $this->tenant->requireId();
        if ($prior = $this->find($device, $id)) {
            return $this->duplicate($id, $prior);
        }
        if ($stale) {
            // Offline for longer than allowed: its outbox is for a person to review, not to be applied blindly.
            return $this->conflict($device, $id, $m, new MutationConflict('device_offline_too_long'));
        }

        try {
            $result = DB::transaction(function () use ($device, $user, $facilityIds, $m, $id, $org) {
                $r = $this->apply($m['type'], (array) ($m['payload'] ?? []), $user, $facilityIds);
                DB::table('sync_mutations')->insert(['organization_id' => $org, 'device_id' => $device->id, 'client_mutation_id' => $id, 'type' => $m['type'], 'status' => 'applied', 'result' => json_encode($r), 'created_at' => now()]);

                return $r;
            });

            return ['client_mutation_id' => $id, 'status' => 'applied'] + $result;
        } catch (UniqueConstraintViolationException $e) {
            // Only a hit on THIS mutation id means "already done". Any other unique violation (a clashing number) is a race the
            // device should retry; it must never be reported as done.
            if ($prior = $this->find($device, $id)) {
                return $this->duplicate($id, $prior);
            }

            return $this->retry($id, 'integrity_race', $e);
        } catch (MutationConflict $c) {
            return $this->conflict($device, $id, $m, $c);
        } catch (\Throwable $e) {
            return $this->classify($device, $id, $m, $e);
        }
    }

    private function duplicate(string $id, object $prior): array
    {
        return ['client_mutation_id' => $id, 'status' => 'duplicate', 'original' => (json_decode($prior->result, true) ?: []) + ['status' => $prior->status]];
    }

    /** A failure that may succeed later: NOT stored, so the same id can be sent again and will run again. */
    private function retry(string $id, string $code, \Throwable $e): array
    {
        report(new \RuntimeException("sync mutation will be retried ({$code}): ".get_class($e).' '.($e instanceof \Illuminate\Database\QueryException ? (string) $e->getCode() : '')));

        return ['client_mutation_id' => $id, 'status' => 'retry', 'code' => $code];
    }

    /** @return array<string,mixed> the result stored and returned for an applied mutation */
    private function apply(string $type, array $p, User $user, array $facilityIds): array
    {
        return match ($type) {
            'vital.record' => $this->vital($p, $user, $facilityIds),
            'patient.register' => $this->register($p, $user, $facilityIds),
            'appointment.check_in' => $this->checkIn($p, $user, $facilityIds),
            default => throw new \InvalidArgumentException('unknown_type'),
        };
    }

    private function vital(array $p, User $user, array $facilityIds): array
    {
        $encounterId = (string) ($p['encounter_id'] ?? '');
        [$encounter] = app(ClinicalAccess::class)->encounter($user, $encounterId, 'vitals.record', true);
        $this->assertInScope($encounter->facility_id, $facilityIds);
        try {
            app(EncounterService::class)->assertOpen($encounter);
        } catch (ClinicalException $e) {
            throw new MutationConflict('encounter_closed', ['encounter_status' => $encounter->status]);
        }
        // The time a reading was taken is clinical fact: an offline device must say when, it is never defaulted to sync time.
        if (empty($p['recorded_at'])) {
            throw ValidationException::withMessages(['recorded_at' => 'recorded_at is required for offline readings.']);
        }
        $data = Validator::make(collect($p)->except('encounter_id')->all(), VitalSign::validationRules())->validate();
        $measurements = collect($data)->except(['recorded_at', 'notes'])->filter(fn ($v) => $v !== null);
        if ($measurements->isEmpty()) {
            throw ValidationException::withMessages(['payload' => 'Record at least one measurement.']);
        }
        $vital = new VitalSign($data + ['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'recorded_by' => $user->id]);
        $vital->save();

        return ['vital_sign_id' => $vital->id];
    }

    private function register(array $p, User $user, array $facilityIds): array
    {
        Gate::forUser($user)->authorize('patients.register');
        $data = Validator::make($p, [
            'first_name' => ['required', 'string', 'max:100'], 'middle_name' => ['nullable', 'string', 'max:100'], 'last_name' => ['required', 'string', 'max:100'],
            'date_of_birth' => ['required', 'date', 'before_or_equal:today', 'after:1900-01-01'], 'sex' => ['required', Rule::in(['male', 'female', 'other', 'unknown'])],
            'phone' => ['nullable', 'string', 'max:30'], 'registered_facility_id' => ['required', 'string', 'size:26'],
        ])->validate();
        $this->assertInScope($data['registered_facility_id'], $facilityIds);
        try {
            $patient = app(PatientService::class)->register($data, $user, false);     // never force: duplicates are for a person to decide
        } catch (PossibleDuplicates $e) {
            throw new MutationConflict('possible_duplicate', ['candidates' => $e->candidates->map(fn ($c) => ['patient_id' => $c['patient']->id, 'mrn' => $c['patient']->mrn, 'score' => $c['score'], 'reasons' => $c['reasons']])->values()->all(), 'blocking' => $e->blocking]);
        }
        $this->audit->record('patient.registered', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $patient->registered_facility_id, 'changes' => ['via' => 'offline_sync']]);

        return ['patient_id' => $patient->id, 'mrn' => $patient->mrn];
    }

    private function checkIn(array $p, User $user, array $facilityIds): array
    {
        Gate::forUser($user)->authorize('queues.manage');
        $appointment = Appointment::query()->find((string) ($p['appointment_id'] ?? ''));
        $queue = Queue::query()->find((string) ($p['queue_id'] ?? ''));
        if (! $appointment || ! $queue) {
            throw new \InvalidArgumentException('not_found');
        }
        $this->assertInScope($appointment->facility_id, $facilityIds);
        if ($queue->facility_id !== $appointment->facility_id) {
            throw new \InvalidArgumentException('queue_facility_mismatch');
        }
        $priority = in_array($p['priority'] ?? 'normal', ['normal', 'urgent', 'emergency'], true) ? ($p['priority'] ?? 'normal') : 'normal';
        try {
            $entry = app(AppointmentService::class)->checkIn($appointment, $queue, $user, $priority);
        } catch (SchedulingException $e) {
            throw new MutationConflict('invalid_state', ['appointment_status' => $appointment->fresh()?->status, 'code' => $e->errorCode]);
        }

        return ['queue_entry_id' => $entry->id, 'ticket_number' => $entry->ticket_number];
    }

    /** A device may only act on facilities it was approved for (and the user still works at). */
    private function assertInScope(string $facilityId, array $facilityIds): void
    {
        if (! in_array($facilityId, $facilityIds, true)) {
            throw new \InvalidArgumentException('outside_device_scope');
        }
    }

    // ---------------------------------------------------------------- recording outcomes

    /** The mutation record and the conflict row are written together or not at all. */
    private function conflict(SyncDevice $device, string $id, array $m, MutationConflict $c): array
    {
        try {
            return DB::transaction(function () use ($device, $id, $m, $c) {
                $mutationId = $this->insertOutcome($device, $id, $m['type'] ?? 'unknown', 'conflict', ['reason' => $c->reason]);
                $row = new SyncConflict(['device_id' => $device->id, 'mutation_id' => $mutationId, 'type' => $m['type'] ?? 'unknown', 'reason' => $c->reason]);
                $row->client_payload = (array) ($m['payload'] ?? []);
                $row->server_state = $c->serverState ?: null;
                $row->status = 'open';
                $row->save();

                return ['client_mutation_id' => $id, 'status' => 'conflict', 'reason' => $c->reason, 'conflict_id' => $row->id];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent retry of the same mutation recorded an outcome first: answer with that, create nothing extra.
            $prior = $this->find($device, $id);

            return $prior ? $this->duplicate($id, $prior) : $this->retry($id, 'integrity_race', new \RuntimeException('conflict insert'));
        }
    }

    /** Deterministic failures are recorded (payload kept, encrypted); anything that could be transient is a retry and is not. */
    private function classify(SyncDevice $device, string $id, array $m, \Throwable $e): array
    {
        [$code, $details] = match (true) {
            $e instanceof ValidationException => ['validation_failed', $e->errors()],
            $e instanceof AuthorizationException => ['forbidden', []],
            $e instanceof ModelNotFoundException => ['not_found', []],
            $e instanceof HttpExceptionInterface => ['http_'.$e->getStatusCode(), []],
            $e instanceof ClinicalException => [$e->errorCode, []],
            $e instanceof \InvalidArgumentException => [in_array($e->getMessage(), self::SAFE_CODES, true) ? $e->getMessage() : 'invalid_request', []],
            default => [null, []],
        };
        if ($code === null) {
            return $this->retry($id, 'server_error', $e);
        }
        try {
            $this->insertOutcome($device, $id, $m['type'] ?? 'unknown', 'rejected', ['code' => $code], (array) ($m['payload'] ?? []));
        } catch (UniqueConstraintViolationException) {
            $prior = $this->find($device, $id);

            return $prior ? $this->duplicate($id, $prior) : $this->retry($id, 'integrity_race', $e);
        }

        return ['client_mutation_id' => $id, 'status' => 'rejected', 'code' => $code] + ($details ? ['details' => $details] : []);
    }

    private function insertOutcome(SyncDevice $device, string $id, string $type, string $status, array $result, ?array $payload = null): int
    {
        DB::table('sync_mutations')->insert(['organization_id' => $this->tenant->requireId(), 'device_id' => $device->id, 'client_mutation_id' => $id, 'type' => $type, 'status' => $status,
            'result' => json_encode($result), 'payload' => $payload === null ? null : Crypt::encryptString(json_encode($payload)), 'created_at' => now()]);

        return (int) DB::getPdo()->lastInsertId();
    }

    private function find(SyncDevice $device, string $id): ?object
    {
        return DB::table('sync_mutations')->where('organization_id', $this->tenant->requireId())->where('device_id', $device->id)->where('client_mutation_id', $id)->first();
    }
}
