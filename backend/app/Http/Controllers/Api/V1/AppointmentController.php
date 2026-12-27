<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\PatientPortal\Services\SlotBookingService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\AppointmentHistory;
use App\Modules\Scheduling\Models\Queue;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Modules\Scheduling\Services\AppointmentService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AppointmentController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly AppointmentService $service, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('appointments.view');
        $data = $request->validate([
            'facility_id' => ['nullable', 'string'], 'patient_id' => ['nullable', 'string'], 'provider_membership_id' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(['requested', 'confirmed', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show'])],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
        ]);
        $query = Appointment::query()->orderBy('starts_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        foreach (['facility_id', 'patient_id', 'provider_membership_id', 'status'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if (! empty($data['from'])) {
            $query->where('starts_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->where('starts_at', '<=', $data['to']);
        }

        $page = $query->cursorPaginate(50);
        // A list of appointments must say WHO is coming. Names are added only for staff who may see patients at all (one lookup, not one per row).
        $people = Gate::allows('patients.view')
            ? Patient::query()->whereIn('id', $page->pluck('patient_id'))->get()->mapWithKeys(fn ($p) => [$p->id => ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->format('Y-m-d'), 'sex' => $p->sex]])
            : collect();
        $page->through(fn ($a) => $a->toArray() + ['patient' => $people[$a->patient_id] ?? null]);

        return response()->json($page);
    }

    /**
     * Times that patients booked online and that are not appointments yet, so that whoever looks at the appointments finds them too. Answering them is done in the
     * booking inbox (MarketplaceController), by reception or whoever runs the listing: only they get the contact details.
     */
    public function online(SlotBookingService $bookings): JsonResponse
    {
        Gate::authorize('appointments.view');

        return response()->json(['data' => $bookings->waiting($this->tenant->membership()->accessibleFacilityIds(),
            Gate::any(['patients.view', 'marketplace.manage']), Gate::any(['appointments.manage', 'marketplace.manage']))]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('appointments.view');
        $appointment = $this->find($id);

        return response()->json(['data' => $appointment, 'history' => AppointmentHistory::query()->where('appointment_id', $appointment->id)->orderBy('id')->get()]);
    }

    /** Book a slot (instant) or, with `preferred_at`, create a request awaiting confirmation. */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $data = $request->validate([
            'patient_id' => ['required', 'string'],
            'slot_id' => ['required_without:preferred_at', 'prohibits:preferred_at', 'string'],
            'facility_id' => ['required_with:preferred_at', 'string'],
            'preferred_at' => ['required_without:slot_id', 'date', 'after:now'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $patient = Patient::query()->findOrFail($data['patient_id']);
        abort_unless($patient->status === 'active', 422, 'The patient record is not active.');

        if (isset($data['slot_id'])) {
            $slot = ScheduleSlot::query()->findOrFail($data['slot_id']);
            abort_unless($this->tenant->membership()->canAccessFacility($slot->facility_id), 404);
            $appointment = $this->service->bookSlot($slot->id, $patient->id, $request->user(), $data['reason'] ?? null);
        } else {
            abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']) && \App\Modules\Facilities\Models\Facility::query()->whereKey($data['facility_id'])->exists(), 404);
            $appointment = $this->service->request($data['facility_id'], $patient->id, CarbonImmutable::parse($data['preferred_at']), $request->user(), $data['reason'] ?? null);
        }
        $this->audit->record('appointment.created', ['entity_type' => 'appointment', 'entity_id' => $appointment->id, 'facility_id' => $appointment->facility_id]);

        return response()->json(['data' => $appointment], 201);
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $slotId = $request->validate(['slot_id' => ['nullable', 'string']])['slot_id'] ?? null;

        return response()->json(['data' => $this->service->confirm($this->find($id), $request->user(), $slotId)]);
    }

    public function reschedule(Request $request, string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $data = $request->validate(['slot_id' => ['required', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $this->service->reschedule($this->find($id), $data['slot_id'], $request->user(), $data['reason'])]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $this->service->cancel($this->find($id), $request->user(), $reason)]);
    }

    public function noShow(Request $request, string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');

        return response()->json(['data' => $this->service->markNoShow($this->find($id), $request->user())]);
    }

    public function checkIn(Request $request, string $id): JsonResponse
    {
        Gate::authorize('queues.manage');
        $data = $request->validate(['queue_id' => ['required', 'string'], 'priority' => ['sometimes', Rule::in(['normal', 'urgent', 'emergency'])]]);
        $queue = Queue::query()->findOrFail($data['queue_id']);
        $entry = $this->service->checkIn($this->find($id), $queue, $request->user(), $data['priority'] ?? 'normal');

        return response()->json(['data' => $entry], 201);
    }

    private function find(string $id): Appointment
    {
        $appointment = Appointment::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($appointment->facility_id), 404);

        return $appointment;
    }
}
