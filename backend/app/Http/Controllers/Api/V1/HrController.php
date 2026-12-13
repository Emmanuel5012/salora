<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\LeaveRequest;
use App\Modules\Operations\Models\Shift;
use App\Modules\Operations\Models\StaffProfile;
use App\Modules\Operations\Services\HrService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class HrController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly HrService $hr) {}

    /** HR staff only see people who work at their facilities (or everyone, for organization-wide HR). */
    private function visibleMembershipIds(): ?array
    {
        $facilities = $this->tenant->membership()->accessibleFacilityIds();

        return $facilities === null ? null : DB::table('user_facilities')->where('organization_id', $this->tenant->id())->whereIn('facility_id', $facilities)->pluck('membership_id')->unique()->values()->all();
    }

    private function membershipOr404(string $id): OrganizationMembership
    {
        $m = OrganizationMembership::query()->with('user')->findOrFail($id);
        $visible = $this->visibleMembershipIds();
        abort_if($visible !== null && ! in_array($m->id, $visible, true), 404);

        return $m;
    }

    // ---------------------------------------------------------------- profiles

    public function staff(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $days = $request->validate(['licence_expiring_within_days' => ['nullable', 'integer', 'min:0', 'max:3650']])['licence_expiring_within_days'] ?? null;
        $q = StaffProfile::query()->orderBy('job_title');
        if (($ids = $this->visibleMembershipIds()) !== null) {
            $q->whereIn('membership_id', $ids);
        }
        $days !== null && $q->whereNotNull('licence_expires_on')->where('licence_expires_on', '<=', now()->addDays((int) $days)->toDateString());
        $rows = $q->limit(300)->get();
        $names = OrganizationMembership::query()->with('user')->whereIn('id', $rows->pluck('membership_id'))->get()->mapWithKeys(fn ($m) => [$m->id => $m->user->name]);

        return response()->json(['data' => $rows->map(fn ($p) => $p->toArray() + ['name' => $names[$p->membership_id] ?? null, 'licence_expired' => $p->licence_expires_on?->isPast() ?? false])]);
    }

    public function upsertProfile(Request $request, string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');
        $m = $this->membershipOr404($membershipId);
        $data = $request->validate([
            'job_title' => ['required', 'string', 'max:255'], 'department_id' => ['nullable', Rule::exists('departments', 'id')->where('organization_id', $this->tenant->id())],
            'employment_type' => ['required', Rule::in(['permanent', 'contract', 'locum', 'intern'])], 'hired_on' => ['nullable', 'date', 'before_or_equal:today'],
            'licence_body' => ['nullable', 'string', 'max:60'], 'licence_number' => ['nullable', 'string', 'max:60'], 'licence_expires_on' => ['nullable', 'date'],
        ]);
        $profile = StaffProfile::query()->where('membership_id', $m->id)->first() ?? new StaffProfile(['membership_id' => $m->id]);
        $profile->fill($data)->save();

        return response()->json(['data' => $profile->refresh()], $profile->wasRecentlyCreated ? 201 : 200);
    }

    // ---------------------------------------------------------------- rosters

    public function shifts(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $f = $request->validate(['facility_id' => ['nullable', 'string', 'size:26'], 'membership_id' => ['nullable', 'string', 'size:26'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $q = Shift::query()->orderBy('starts_at');
        $this->limitFacilities($q);
        foreach (['facility_id', 'membership_id'] as $c) {
            isset($f[$c]) && $q->where($c, $f[$c]);
        }
        isset($f['from']) && $q->where('ends_at', '>=', $f['from']);
        isset($f['to']) && $q->where('starts_at', '<=', $f['to']);

        return response()->json(['data' => $q->limit(500)->get()]);
    }

    public function createShift(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'membership_id' => ['required', 'string', 'size:26'],
            'starts_at' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'], 'ends_at' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'], 'kind' => ['required', Rule::in(['day', 'night', 'on_call', 'other'])],
        ]);
        $this->facilityOr404($data['facility_id']);
        $this->membershipOr404($data['membership_id']);

        return response()->json(['data' => $this->hr->createShift($data['facility_id'], $data['membership_id'], $data['starts_at'], $data['ends_at'], $data['kind'])], 201);
    }

    public function cancelShift(string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        $shift = Shift::query()->findOrFail($id);
        $this->facilityOr404($shift->facility_id);
        abort_if($shift->status === 'cancelled', 409, 'This shift is already cancelled.');
        $shift->status = 'cancelled';
        $shift->save();

        return response()->json(['data' => $shift->refresh()]);
    }

    public function myShifts(): JsonResponse
    {
        return response()->json(['data' => Shift::query()->where('membership_id', $this->tenant->membership()->id)->where('status', 'planned')->where('ends_at', '>=', now())->orderBy('starts_at')->limit(100)->get()]);
    }

    // ---------------------------------------------------------------- leave (self-service plus HR decision)

    public function requestLeave(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['annual', 'sick', 'maternity', 'paternity', 'study', 'unpaid', 'other'])], 'starts_on' => ['required', 'date', 'after_or_equal:today', 'before:2037-12-31'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'before:2037-12-31'], 'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->hr->requestLeave($this->tenant->membership()->id, $data)], 201);
    }

    public function myLeave(): JsonResponse
    {
        return response()->json(['data' => LeaveRequest::query()->where('membership_id', $this->tenant->membership()->id)->latest('id')->limit(100)->get()]);
    }

    public function cancelLeave(string $id): JsonResponse
    {
        return response()->json(['data' => $this->hr->cancelLeave($id, $this->tenant->membership()->id)]);
    }

    public function leaveRequests(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $status = $request->validate(['status' => ['nullable', Rule::in(['requested', 'approved', 'rejected', 'cancelled'])]])['status'] ?? null;
        $q = LeaveRequest::query()->latest('id');
        if (($ids = $this->visibleMembershipIds()) !== null) {
            $q->whereIn('membership_id', $ids);
        }
        $status && $q->where('status', $status);

        return response()->json(['data' => $q->limit(200)->get()]);
    }

    public function decideLeave(Request $request, string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        $leave = LeaveRequest::query()->findOrFail($id);
        $this->membershipOr404($leave->membership_id);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:300']]);
        [$l, $clashes] = $this->hr->decideLeave($leave->id, $data['decision'] === 'approve', $data['note'] ?? null, $request->user(), $this->tenant->membership()->id);

        return response()->json(['data' => $l, 'clashing_shifts' => $clashes]);
    }

    // ---------------------------------------------------------------- attendance

    public function clock(Request $request): JsonResponse
    {
        $data = $request->validate(['facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'event' => ['required', Rule::in(['in', 'out'])]]);

        return response()->json(['data' => $this->hr->clock($this->tenant->membership()->id, $data['facility_id'], $data['event'])], 201);
    }

    public function attendance(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $f = $request->validate(['membership_id' => ['nullable', 'string', 'size:26'], 'date' => ['nullable', 'date']]);
        $q = DB::table('attendance_events')->where('organization_id', $this->tenant->id())->orderByDesc('id');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('facility_id', $ids);
        }
        isset($f['membership_id']) && $q->where('membership_id', $f['membership_id']);
        isset($f['date']) && $q->whereDate('occurred_at', $f['date']);

        return response()->json(['data' => $q->limit(300)->get(['membership_id', 'facility_id', 'event', 'occurred_at'])]);
    }
}
