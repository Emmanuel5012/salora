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
        $device = $this->deviceOr404($id);
        // A person may revoke their own lost device; managers may revoke any in their facilities.
        abort_unless($device->user_id === $request->user()->id || Gate::allows('sync.devices.manage'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return response()->json(['data' => $this->devices->revoke($id, $request->user(), $data['reason'])]);
    }

    // ---------------------------------------------------------------- device side (token ability "sync")

    /** Changes after a cursor for the facilities this device holds. */
    public function changes(Request $request): JsonResponse
    {
        $device = $request->attributes->get('sync_device');
        $in = $request->validate(['cursor' => ['required', 'integer', 'min:0'], 'limit' => ['nullable', 'integer', 'min:1', 'max:200']]);
        $facilities = $this->facilities($device);
        $pruned = (int) DB::table('sync_state')->where('organization_id', $this->tenant->id())->value('pruned_up_to');
        if ($request->attributes->get('sync_stale') || ($in['cursor'] > 0 && $in['cursor'] < $pruned)) {
            throw new SyncException('full_resync_required', 'Your device is too far behind. Discard local data and load a fresh snapshot.', 409, ['wipe' => true]);
        }
        $limit = (int) ($in['limit'] ?? 100);
        $rows = DB::table('sync_changes')->where('organization_id', $this->tenant->id())->whereIn('facility_id', $facilities)->where('id', '>', $in['cursor'])->orderBy('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json(['data' => $rows->map(fn ($r) => ['seq' => (int) $r->id, 'type' => $r->entity_type, 'id' => $r->entity_id, 'op' => $r->op, 'facility_id' => $r->facility_id, 'data' => json_decode(Crypt::decryptString($r->payload), true)])->all(),
            'next_cursor' => (int) ($rows->last()->id ?? $in['cursor']), 'has_more' => $more, 'server_time' => now()->toIso8601String()]);
    }

    /**
     * The working set for first load or a full re-sync: patients with activity at the device's facilities around now (queue, appointments,
     * admissions, open emergency visits), their basic card, allergies and recent vitals. `cursor` is taken BEFORE reading and handed back on
     * every page, so changes made while paging are picked up by the feed afterwards.
     */
    public function snapshot(Request $request): JsonResponse
    {
        $device = $request->attributes->get('sync_device');
        $in = $request->validate(['after' => ['nullable', 'string', 'size:26'], 'cursor' => ['nullable', 'integer', 'min:0'], 'limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $facilities = $this->facilities($device);
        $org = $this->tenant->requireId();
        $cursor = $in['cursor'] ?? (int) DB::table('sync_changes')->where('organization_id', $org)->whereIn('facility_id', $facilities)->max('id');
        $today = now()->format('Y-m-d');
        $window = [now()->subHours(12), now()->addDay()];

        $ids = DB::table('queue_entries as e')->join('queues as q', 'q.id', '=', 'e.queue_id')->where('e.organization_id', $org)->whereIn('q.facility_id', $facilities)->where('e.queue_date', $today)->select('e.patient_id')
            ->union(DB::table('appointments')->where('organization_id', $org)->whereIn('facility_id', $facilities)->whereBetween('starts_at', $window)->whereNotIn('status', ['cancelled'])->select('patient_id'))
            ->union(DB::table('admissions')->where('organization_id', $org)->whereIn('facility_id', $facilities)->where('status', 'admitted')->select('patient_id'))
            ->union(DB::table('ed_visits')->where('organization_id', $org)->whereIn('facility_id', $facilities)->whereIn('status', ['waiting_triage', 'waiting', 'in_treatment'])->whereNotNull('patient_id')->select('patient_id'));
        $limit = (int) ($in['limit'] ?? 25);
        $page = DB::query()->fromSub($ids, 'w')->when($in['after'] ?? null, fn ($q, $a) => $q->where('patient_id', '>', $a))->orderBy('patient_id')->limit($limit + 1)->pluck('patient_id');
        $more = $page->count() > $limit;
        $page = $page->take($limit);

        $items = [];
        foreach (\App\Modules\Patients\Models\Patient::query()->whereIn('id', $page)->orderBy('id')->get() as $p) {
            $allergies = \App\Modules\Patients\Models\PatientAllergy::query()->where('patient_id', $p->id)->where('status', 'active')->get(['allergen', 'severity'])->map(fn ($a) => ['allergen' => $a->allergen, 'severity' => $a->severity])->all();
            $items[] = ['type' => 'patient', 'data' => ['id' => $p->id, 'mrn' => $p->mrn, 'first_name' => $p->first_name, 'middle_name' => $p->middle_name, 'last_name' => $p->last_name,
                'date_of_birth' => $p->date_of_birth?->format('Y-m-d'), 'sex' => $p->sex, 'status' => $p->status, 'allergies' => $allergies]];
            foreach (\App\Modules\Clinical\Models\VitalSign::query()->where('patient_id', $p->id)->where('entered_in_error', false)->orderByDesc('recorded_at')->limit(5)->get() as $v) {
                $items[] = ['type' => 'vital_sign', 'data' => ['id' => $v->id, 'patient_id' => $v->patient_id, 'encounter_id' => $v->encounter_id, 'recorded_at' => $v->recorded_at?->toIso8601String(), 'temperature_c' => $v->temperature_c,
                    'pulse_bpm' => $v->pulse_bpm, 'respiratory_rate' => $v->respiratory_rate, 'systolic_mmhg' => $v->systolic_mmhg, 'diastolic_mmhg' => $v->diastolic_mmhg, 'spo2_percent' => $v->spo2_percent]];
            }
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

        return response()->json(['data' => SyncConflict::query()->where('status', $status)->whereIn('device_id', $deviceIds)->latest('id')->limit(100)->get()]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        Gate::authorize('sync.conflicts.resolve');
        $c = SyncConflict::query()->findOrFail($id);
        $this->deviceOr404($c->device_id);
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
