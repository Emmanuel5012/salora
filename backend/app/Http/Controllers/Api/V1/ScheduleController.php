<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Scheduling\Models\DoctorSchedule;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Modules\Scheduling\Services\SlotGenerator;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ScheduleController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly SlotGenerator $generator) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('appointments.view');
        $query = DoctorSchedule::query()->orderBy('weekday')->orderBy('start_time');
        $this->limitToFacilities($query);
        if ($request->filled('provider_membership_id')) {
            $query->where('provider_membership_id', $request->string('provider_membership_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('organization_id', $this->tenant->id())],
            'provider_membership_id' => ['required', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->id())->where('status', 'active')],
            'weekday' => ['required', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'slot_minutes' => ['required', 'integer', 'between:5,240'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        $this->assertIsClinician($data['provider_membership_id']);

        $schedule = DoctorSchedule::query()->create($data);
        $created = $this->generator->generate($schedule, CarbonImmutable::today(), CarbonImmutable::today()->addDays(27));

        return response()->json(['data' => $schedule, 'meta' => ['slots_created' => $created]], 201);
    }

    public function generate(Request $request, string $id): JsonResponse
    {
        Gate::authorize('appointments.manage');
        $schedule = DoctorSchedule::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($schedule->facility_id), 404);
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        abort_if($from->diffInDays($to) > SlotGenerator::MAX_DAYS, 422, 'Generate at most '.SlotGenerator::MAX_DAYS.' days at a time.');

        return response()->json(['data' => ['slots_created' => $this->generator->generate($schedule, $from, $to)]]);
    }

    public function slots(Request $request): JsonResponse
    {
        Gate::authorize('appointments.view');
        $data = $request->validate([
            'facility_id' => ['nullable', 'string'], 'provider_membership_id' => ['nullable', 'string'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'status' => ['nullable', Rule::in(['open', 'held', 'booked', 'blocked'])],
        ]);
        $query = ScheduleSlot::query()->where('starts_at', '>=', $data['from'] ?? now())->orderBy('starts_at')->limit(200);
        $this->limitToFacilities($query);
        $query->where('status', $data['status'] ?? 'open');
        foreach (['facility_id', 'provider_membership_id'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if (! empty($data['to'])) {
            $query->where('starts_at', '<=', $data['to']);
        }

        return response()->json(['data' => $query->get(['id', 'facility_id', 'provider_membership_id', 'starts_at', 'ends_at', 'status'])]);
    }

    private function limitToFacilities($query): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
    }

    /** Only clinicians (people whose role can record diagnoses) can own a schedule. */
    private function assertIsClinician(string $membershipId): void
    {
        $user = OrganizationMembership::query()->with('user')->findOrFail($membershipId)->user;
        $user->unsetRelation('roles')->unsetRelation('permissions');
        abort_unless($user->can('diagnoses.modify'), 422, 'The selected staff member is not a clinician.');
    }
}
