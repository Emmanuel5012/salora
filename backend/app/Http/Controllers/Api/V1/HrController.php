<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\LeaveRequest;
use App\Modules\Operations\Models\Shift;
use App\Modules\Operations\Models\StaffProfile;
use App\Modules\Operations\Services\HrService;
use App\Modules\Operations\Services\StaffBook;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class HrController extends Controller
{
    use ScopesToFacilities;

    private const MOST = 3000;

    public function __construct(private readonly TenantContext $tenant, private readonly HrService $hr, private readonly StaffBook $book) {}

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

    /** Everybody who works at the caller's facilities. With `licence_expiring_within_days`: only those whose licence ends by then, or has ended. */
    public function staff(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $days = $request->validate(['licence_expiring_within_days' => ['nullable', 'integer', 'min:0', 'max:3650']])['licence_expiring_within_days'] ?? null;
        $rows = $this->book->people($this->visibleMembershipIds());
        if ($days !== null) {
            $by = $this->book->today()->addDays((int) $days)->toDateString();
            $rows = $rows->filter(fn ($r) => $r['licence_expires_on'] !== null && $r['licence_expires_on'] <= $by)->sortBy('licence_expires_on')->values();
        }

        return response()->json(['data' => $rows]);
    }

    /** One person, with the number of their licence. */
    public function person(string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');

        return response()->json(['data' => $this->book->one($this->membershipOr404($membershipId), $this->tenant->membership())]);
    }

    /** Today: who is planned and has clocked in, who is here without a shift, who is away. */
    public function day(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $f = $request->validate(['facility_id' => ['nullable', 'string', 'size:26']])['facility_id'] ?? null;
        $f && $this->facilityOr404($f);
        $people = $this->visibleMembershipIds();
        if ($f) {
            $there = DB::table('user_facilities')->where('organization_id', $this->tenant->id())->where('facility_id', $f)->pluck('membership_id')->unique()->all();
            $people = $people === null ? $there : array_values(array_intersect($people, $there));
        }

        return response()->json(['data' => $this->book->day($f ? [$f] : $this->tenant->membership()->accessibleFacilityIds(), $people)]);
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
        $f = $request->validate(['facility_id' => ['nullable', 'string', 'size:26'], 'membership_id' => ['nullable', 'string', 'size:26'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'status' => ['nullable', Rule::in(['planned', 'cancelled'])]]);
        $q = Shift::query()->orderBy('starts_at')->orderBy('id');
        $this->limitFacilities($q);
        foreach (['facility_id', 'membership_id', 'status'] as $c) {
            isset($f[$c]) && $q->where($c, $f[$c]);
        }
        isset($f['from']) && $q->where('ends_at', '>=', $f['from']);
        isset($f['to']) && $q->where('starts_at', '<=', $f['to']);

        // A week of a large hospital is some thousand shifts. If there are more, the answer says so: a roster with shifts missing would be a trap.
        $rows = $q->limit(self::MOST + 1)->get();

        return response()->json(['data' => $this->book->shifts($rows->take(self::MOST)), 'more' => $rows->count() > self::MOST]);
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

    /** The same shift for one person on several days. Days that are not possible come back with the reason. */
    public function planShifts(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'membership_id' => ['required', 'string', 'size:26'],
            'kind' => ['required', Rule::in(['day', 'night', 'on_call', 'other'])], 'times' => ['required', 'array', 'min:1', 'max:62'],
            'times.*.starts_at' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'], 'times.*.ends_at' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'],
        ]);
        $this->facilityOr404($data['facility_id']);
        $this->membershipOr404($data['membership_id']);
        $done = $this->hr->plan($data['facility_id'], $data['membership_id'], $data['kind'], $data['times'], $request->user());

        return response()->json(['data' => ['planned' => count($done['planned']), 'refused' => $done['refused']]], $done['planned'] ? 201 : 200);
    }

    public function cancelShift(Request $request, string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        $shift = Shift::query()->findOrFail($id);
        $this->facilityOr404($shift->facility_id);

        return response()->json(['data' => $this->hr->cancelShift($shift->id, $request->user())]);
    }

    public function myShifts(): JsonResponse
    {
        return response()->json(['data' => $this->book->shifts(Shift::query()->where('membership_id', $this->tenant->membership()->id)->where('status', 'planned')->where('ends_at', '>=', now())->orderBy('starts_at')->limit(100)->get())]);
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
        $me = $this->tenant->membership();

        return response()->json(['data' => $this->book->leave(LeaveRequest::query()->where('membership_id', $me->id)->latest('id')->limit(100)->get(), $me)]);
    }

    public function cancelLeave(string $id): JsonResponse
    {
        return response()->json(['data' => $this->hr->cancelLeave($id, $this->tenant->membership()->id)]);
    }

    public function leaveRequests(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $f = $request->validate(['status' => ['nullable', Rule::in(['requested', 'approved', 'rejected', 'cancelled'])], 'membership_id' => ['nullable', 'string', 'size:26'], 'from' => ['nullable', 'date']]);
        $q = LeaveRequest::query()->latest('id');
        if (($ids = $this->visibleMembershipIds()) !== null) {
            $q->whereIn('membership_id', $ids);
        }
        isset($f['status']) && $q->where('status', $f['status']);
        isset($f['membership_id']) && $q->where('membership_id', $f['membership_id']);
        isset($f['from']) && $q->where('ends_on', '>=', $f['from']);

        return response()->json(['data' => $this->book->leave($q->limit(200)->get(), $this->tenant->membership())]);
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

    /** Whether the caller is clocked in, and their last two weeks. */
    public function myAttendance(): JsonResponse
    {
        return response()->json(['data' => $this->book->clock($this->tenant->membership()->id)]);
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

        return response()->json(['data' => $this->book->attendance($q->limit(300)->get(['membership_id', 'facility_id', 'event', 'occurred_at']))]);
    }
}
