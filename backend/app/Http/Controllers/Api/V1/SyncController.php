<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Sync\Models\SyncConflict;
use App\Modules\Sync\Models\SyncDevice;
use App\Modules\Sync\Services\SyncDeviceService;
use App\Modules\Sync\Services\SyncMutationService;
use App\Modules\Sync\SyncException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SyncController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant, private readonly SyncDeviceService $devices, private readonly SyncMutationService $mutations, private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- enrolment (normal login token)

    public function requestDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'platform' => ['required', Rule::in(['android', 'ios', 'other'])],
            'facility_ids' => ['required', 'array', 'min:1', 'max:5'], 'facility_ids.*' => ['required', 'string', 'size:26', 'distinct']]);

        return response()->json(['data' => $this->devices->request($request->user(), $data['name'], $data['platform'], $data['facility_ids'])], 201);
    }

    public function myDevices(Request $request): JsonResponse
    {
        return response()->json(['data' => SyncDevice::query()->where('user_id', $request->user()->id)->latest('id')->get()]);
    }

    public function issueToken(Request $request, string $id): JsonResponse
    {
        [$device, $plain] = $this->devices->issueToken($id, $request->user());

        return response()->json(['data' => ['device' => $device, 'token' => $plain, 'note' => 'Shown once. Store it in the device keystore. It only works for sync and is revoked with the device.']], 201);
    }

    public function devices(Request $request): JsonResponse
    {
        Gate::authorize('sync.devices.manage');
        $status = $request->validate(['status' => ['nullable', Rule::in(['requested', 'approved', 'revoked'])]])['status'] ?? null;
        $q = SyncDevice::query()->latest('id');
        $status && $q->where('status', $status);
        $rows = $q->limit(200)->get()->filter(fn ($d) => collect($d->facility_ids)->every(fn ($f) => $this->tenant->membership()->canAccessFacility($f)))->values();

        return response()->json(['data' => $rows]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        Gate::authorize('sync.devices.manage');
        $this->deviceOr404($id);

        return response()->json(['data' => $this->devices->approve($id, $request->user())]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $device = SyncDevice::query()->findOrFail($id);
        // The owner may always revoke a lost device, even after losing access to some of its facilities. A manager needs access to at least one of them.
        $owner = $device->user_id === $request->user()->id;
        $manager = Gate::allows('sync.devices.manage') && collect($device->facility_ids)->contains(fn ($f) => $this->tenant->membership()->canAccessFacility($f));
        abort_unless($owner || $manager, $owner || Gate::allows('sync.devices.manage') ? 404 : 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return response()->json(['data' => $this->devices->revoke($id, $request->user(), $data['reason'])]);
    }

    // ---------------------------------------------------------------- device side (token ability "sync")

    /** Which feed item types this user may read online, mirrored here: a device never gets more than its user could fetch with a login. */
    private function mayRead(string $type): bool
    {
        return match ($type) {
            'patient' => Gate::allows('patients.view'),
            'vital_sign' => Gate::allows('clinical-notes.view'),
            'encounter' => Gate::any(['encounters.manage', 'clinical-notes.view']),
            'queue_entry', 'queue', 'appointment' => Gate::any(['queues.manage', 'appointments.view', 'appointments.manage']),
            default => false,
        };
    }

    /** Removes what the user may not see (and whole items they may not read). */
    private function filterItem(string $type, array $data): ?array
    {
        if (! $this->mayRead($type)) {
            return null;
        }
        if ($type === 'patient' && ! Gate::allows('patient-history.view')) {
            $data['allergies'] = [];
        }

        return $data;
    }

    /** Changes after a cursor for the facilities this device holds. */
    public function changes(Request $request): JsonResponse
    {
        $device = $request->attributes->get('sync_device');
        $in = $request->validate(['cursor' => ['required', 'integer', 'min:0'], 'limit' => ['nullable', 'integer', 'min:1', 'max:200']]);
        abort_unless(Gate::allows('patients.view'), 403, 'Your role cannot hold patient data on a device.');
        $facilities = $this->facilities($device);
        $org = $this->tenant->requireId();
        $pruned = (int) DB::table('sync_state')->where('organization_id', $org)->value('pruned_up_to');
        if ($request->attributes->get('sync_stale') || ($in['cursor'] > 0 && $in['cursor'] < $pruned)) {
            throw new SyncException('full_resync_required', 'Your device is too far behind. Discard local data and load a fresh snapshot.', 409, ['wipe' => true]);
        }
        $limit = (int) ($in['limit'] ?? 100);
        $settled = now()->subSeconds((int) config('salora.sync.feed_lag_seconds', 5));
        $rows = DB::table('sync_changes')->where('organization_id', $org)->whereIn('facility_id', $facilities)->where('id', '>', $in['cursor'])->where('created_at', '<=', $settled)->orderBy('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        // With nothing left to read, move the cursor to the organization's newest SETTLED row: rows of other facilities must not hold a quiet device
        // behind the prune point (which would force a pointless full re-sync).
        $next = $more ? (int) $rows->last()->id : max((int) ($rows->last()->id ?? 0), (int) $in['cursor'], (int) DB::table('sync_changes')->where('organization_id', $org)->where('created_at', '<=', $settled)->max('id'));

        $out = [];
        foreach ($rows as $r) {
            $data = $this->filterItem($r->entity_type, json_decode(Crypt::decryptString($r->payload), true));
            $data !== null && $out[] = ['seq' => (int) $r->id, 'type' => $r->entity_type, 'id' => $r->entity_id, 'op' => $r->op, 'facility_id' => $r->facility_id, 'data' => $data];
        }

        return response()->json(['data' => $out, 'next_cursor' => $next, 'has_more' => $more, 'server_time' => now()->toIso8601String()]);
    }

    /**
     * The working set for first load or a full re-sync: patients with activity at the device's facilities around now (queue, appointments,
     * admissions, open emergency visits), their card, allergies, open encounters, today's queue entries and appointments, and recent vitals.
     * `cursor` is taken BEFORE reading and handed back on every page, so changes made while paging are picked up by the feed afterwards.
     * A device that had gone stale becomes current again only when it reads the LAST page.
     */
    public function snapshot(Request $request): JsonResponse
    {
        $device = $request->attributes->get('sync_device');
        $in = $request->validate(['after' => ['nullable', 'string', 'size:26'], 'cursor' => ['nullable', 'integer', 'min:0'], 'limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        abort_unless(Gate::allows('patients.view'), 403, 'Your role cannot hold patient data on a device.');
        $facilities = $this->facilities($device);
        $org = $this->tenant->requireId();
        $settled = now()->subSeconds((int) config('salora.sync.feed_lag_seconds', 5));
        $cursor = $in['cursor'] ?? (int) DB::table('sync_changes')->where('organization_id', $org)->where('created_at', '<=', $settled)->max('id');
        $today = now()->format('Y-m-d');
        $window = [now()->subHours(12), now()->addDay()];

        $ids = DB::table('queue_entries as e')->join('queues as q', 'q.id', '=', 'e.queue_id')->where('e.organization_id', $org)->whereIn('q.facility_id', $facilities)->where('e.queue_date', $today)->select('e.patient_id')
            ->union(DB::table('appointments')->where('organization_id', $org)->whereIn('facility_id', $facilities)->whereBetween('starts_at', $window)->whereNotIn('status', ['cancelled'])->select('patient_id'))
            ->union(DB::table('admissions')->where('organization_id', $org)->whereIn('facility_id', $facilities)->where('status', 'admitted')->select('patient_id'))
            ->union(DB::table('encounters')->where('organization_id', $org)->whereIn('facility_id', $facilities)->where('status', 'open')->select('patient_id'))
            ->union(DB::table('ed_visits')->where('organization_id', $org)->whereIn('facility_id', $facilities)->whereIn('status', ['waiting_triage', 'waiting', 'in_treatment'])->whereNotNull('patient_id')->select('patient_id'));
        $limit = (int) ($in['limit'] ?? 25);
        $page = DB::query()->fromSub($ids, 'w')->when($in['after'] ?? null, fn ($q, $a) => $q->where('patient_id', '>', $a))->orderBy('patient_id')->limit($limit + 1)->pluck('patient_id');
        $more = $page->count() > $limit;
        $page = $page->take($limit);

        $rec = app(\App\Modules\Sync\Services\SyncRecorder::class);
        $items = [];
        $add = function (string $type, array $data) use (&$items) {
            if (($d = $this->filterItem($type, $data)) !== null) {
                $items[] = ['type' => $type, 'data' => $d];
            }
        };
        // The queues of the device's facilities travel once, with the first page: an offline check-in has to name one.
        if (! ($in['after'] ?? null)) {
            foreach (\App\Modules\Scheduling\Models\Queue::query()->whereIn('facility_id', $facilities)->orderBy('id')->get() as $q) {
                $add('queue', $rec->queuePayload($q));
            }
        }
        foreach (\App\Modules\Patients\Models\Patient::query()->whereIn('id', $page)->orderBy('id')->get() as $p) {
            $add('patient', $rec->patientPayload($p));
            foreach (\App\Modules\Clinical\Models\Encounter::query()->where('patient_id', $p->id)->where('status', 'open')->whereIn('facility_id', $facilities)->get() as $e) {
                $add('encounter', $rec->encounterPayload($e));
            }
            foreach (\App\Modules\Scheduling\Models\Appointment::query()->where('patient_id', $p->id)->whereIn('facility_id', $facilities)->whereBetween('starts_at', $window)->where('status', '<>', 'cancelled')->get() as $a) {
                $add('appointment', $rec->appointmentPayload($a));
            }
            foreach (\App\Modules\Scheduling\Models\QueueEntry::query()->where('patient_id', $p->id)->where('queue_date', $today)->whereIn('queue_id', \App\Modules\Scheduling\Models\Queue::query()->whereIn('facility_id', $facilities)->select('id'))->get() as $qe) {
                $add('queue_entry', $rec->queueEntryPayload($qe));
            }
            foreach (\App\Modules\Clinical\Models\VitalSign::query()->where('patient_id', $p->id)->where('entered_in_error', false)->orderByDesc('recorded_at')->limit(5)->get() as $v) {
                $add('vital_sign', $rec->vitalPayload($v));
            }
        }
        if (! $more && $request->attributes->get('sync_stale')) {
            $device->forceFill(['last_seen_at' => now()])->save();     // the device finished a fresh load: it is current again
        }

        return response()->json(['data' => $items, 'cursor' => $cursor, 'next_after' => $more ? $page->last() : null, 'has_more' => $more, 'server_time' => now()->toIso8601String()]);
    }

    public function push(Request $request): JsonResponse
    {
        $device = $request->attributes->get('sync_device');
        $data = $request->validate([
            'device_time' => ['required', 'date'],
            'mutations' => ['required', 'array', 'min:1', 'max:'.(int) config('salora.sync.max_batch', 50)],
            'mutations.*.client_mutation_id' => ['required', 'uuid', 'distinct'],
            'mutations.*.type' => ['required', 'string', 'max:30'],
            'mutations.*.payload' => ['present', 'array'],
        ]);
        $offset = (int) now()->diffInSeconds(\Carbon\Carbon::parse($data['device_time']), false);
        $device->forceFill(['clock_offset_seconds' => $offset])->save();
        if (abs($offset) > (int) config('salora.sync.max_clock_skew_seconds', 300)) {
            throw new SyncException('clock_skew', 'The device clock is too far from the server clock. Fix the clock before syncing.', 409, ['offset_seconds' => $offset]);
        }
        $facilities = $this->facilities($device);
        $results = $this->mutations->process($device, $request->user(), $facilities, $data['mutations'], (bool) $request->attributes->get('sync_stale'));

        return response()->json(['data' => $results, 'server_time' => now()->toIso8601String()]);
    }

    public function myConflicts(Request $request): JsonResponse
    {
        $device = $request->attributes->get('sync_device');

        return response()->json(['data' => SyncConflict::query()->where('device_id', $device->id)->latest('id')->limit(100)->get(['id', 'type', 'reason', 'status', 'resolution_note', 'created_at'])]);
    }

    // ---------------------------------------------------------------- conflict review (normal login token)

    public function conflicts(Request $request): JsonResponse
    {
        Gate::authorize('sync.conflicts.resolve');
        $status = $request->validate(['status' => ['nullable', Rule::in(['open', 'resolved'])]])['status'] ?? 'open';
        $deviceIds = SyncDevice::query()->get()->filter(fn ($d) => collect($d->facility_ids)->every(fn ($f) => $this->tenant->membership()->canAccessFacility($f)))->pluck('id');

        $q = SyncConflict::query()->where('status', $status)->whereIn('device_id', $deviceIds)->latest('id')->limit(100);
        Gate::allows('clinical-notes.view') || $q->where('type', '<>', 'vital.record');     // measurements are clinical data

        return response()->json(['data' => $q->get()]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        Gate::authorize('sync.conflicts.resolve');
        $c = SyncConflict::query()->findOrFail($id);
        $device = $this->deviceOr404($c->device_id);
        abort_if($c->type === 'vital.record' && ! Gate::allows('clinical-notes.view'), 404);
        abort_if($device->user_id === $request->user()->id, 403, 'Someone other than the device owner must review its conflicts.');
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        $updated = SyncConflict::query()->whereKey($c->id)->where('status', 'open')->update(['status' => 'resolved', 'resolved_by' => $request->user()->id, 'resolved_at' => now(), 'resolution_note' => $data['note'], 'updated_at' => now()]);
        abort_if($updated === 0, 409, 'Already resolved.');
        $this->audit->record('sync.conflict.resolved', ['entity_type' => 'sync_conflict', 'entity_id' => $c->id]);

        return response()->json(['data' => $c->refresh()]);
    }

    // ---------------------------------------------------------------- helpers

    private function deviceOr404(string $id): SyncDevice
    {
        $d = SyncDevice::query()->findOrFail($id);
        foreach ($d->facility_ids ?? [] as $f) {
            abort_unless($this->tenant->membership()->canAccessFacility($f), 404);
        }

        return $d;
    }

    /** @return array<int,string> */
    private function facilities(SyncDevice $device): array
    {
        $f = $this->devices->facilitiesFor($device, $this->tenant->membership());
        if ($f === []) {
            throw new SyncException('no_facilities', 'This device has no facility it may use any more.', 403);
        }

        return $f;
    }
}
