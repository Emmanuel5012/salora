<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Models\QueueEntry;
use App\Modules\Scheduling\Models\WaitlistEntry;
use App\Modules\Scheduling\Services\AppointmentService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class QueueController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly AppointmentService $service) {}

    public function index(): JsonResponse
    {
        Gate::authorize('appointments.view');
        $query = Queue::query()->orderBy('name');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('queues.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('organization_id', $this->tenant->id())],
            'name' => ['required', 'string', 'max:255'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);

        return response()->json(['data' => Queue::query()->create($data)], 201);
    }

    /** Today's board, ordered by urgency then arrival. */
    public function show(string $id): JsonResponse
    {
        Gate::authorize('appointments.view');
        $queue = $this->find($id);
        $entries = QueueEntry::query()->where('queue_id', $queue->id)->where('queue_date', $this->service->localDate($queue->facility_id, now()))
            ->whereIn('status', ['waiting', 'called', 'in_service'])->get()
            ->sortBy([fn ($a, $b) => ['emergency' => 0, 'urgent' => 1, 'normal' => 2][$a->priority] <=> ['emergency' => 0, 'urgent' => 1, 'normal' => 2][$b->priority], ['ticket_number', 'asc']])
            ->values();

        // The board needs to say WHO is waiting. Names are only added for staff who may see patients at all (one lookup, not one per row).
        $people = Gate::allows('patients.view')
            ? \App\Modules\Patients\Models\Patient::query()->whereIn('id', $entries->pluck('patient_id'))->get()->mapWithKeys(fn ($p) => [$p->id => ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->format('Y-m-d'), 'sex' => $p->sex]])
            : collect();

        return response()->json(['data' => $queue, 'entries' => $entries->map(fn ($e) => $e->toArray() + ['patient' => $people[$e->patient_id] ?? null])]);
    }

    public function walkIn(Request $request, string $id): JsonResponse
    {
        Gate::authorize('queues.manage');
        $data = $request->validate([
            'patient_id' => ['required', 'string'], 'reason' => ['nullable', 'string', 'max:500'],
            'priority' => ['sometimes', Rule::in(['normal', 'urgent', 'emergency'])],
        ]);
        $patient = Patient::query()->findOrFail($data['patient_id']);
        abort_unless($patient->status === 'active', 422, 'The patient record is not active.');

        return response()->json(['data' => $this->service->walkIn($this->find($id), $patient->id, $request->user(), $data['reason'] ?? null, $data['priority'] ?? 'normal')], 201);
    }

    public function advance(Request $request, string $id, string $action): JsonResponse
    {
        Gate::authorize('queues.manage');
        abort_unless(in_array($action, ['call', 'start', 'complete', 'leave'], true), 404);
        $entry = QueueEntry::query()->findOrFail($id);
        $this->find($entry->queue_id);   // enforces facility scope

        return response()->json(['data' => $this->service->advanceEntry($entry, $action, $request->user())]);
    }

    // ---- waiting list ----

    public function waitlist(): JsonResponse
    {
        Gate::authorize('appointments.view');
        $query = WaitlistEntry::query()->whereIn('status', ['waiting', 'offered'])->orderBy('created_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function addToWaitlist(Request $request): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'patient_id' => ['required', 'string'],
            'provider_membership_id' => ['nullable', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->id())],
            'earliest_at' => ['nullable', 'date'], 'latest_at' => ['nullable', 'date', 'after_or_equal:earliest_at'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        Patient::query()->where('status', 'active')->findOrFail($data['patient_id']);

        return response()->json(['data' => WaitlistEntry::query()->create($data + ['created_by' => $request->user()->id])], 201);
    }

    public function removeFromWaitlist(string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $entry = WaitlistEntry::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($entry->facility_id), 404);
        $entry->forceFill(['status' => 'cancelled'])->save();

        return response()->json(['data' => $entry]);
    }

    private function find(string $id): Queue
    {
        $queue = Queue::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($queue->facility_id), 404);

        return $queue;
    }
}
