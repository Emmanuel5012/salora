<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Communication\Services\Notifier;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\Appraisal;
use App\Modules\Operations\Models\LeaveEntitlement;
use App\Modules\Operations\Models\PublicHoliday;
use App\Modules\Operations\Models\TrainingCourse;
use App\Modules\Operations\Models\TrainingRecord;
use App\Modules\Operations\Services\HrService;
use App\Modules\Operations\Services\StaffBook;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Public holidays, leave allowances and balances, training and its compliance, and appraisals. HR sees only people who work at the facilities they do
 * (organization-wide HR sees everyone). An appraisal is visible to HR and to the person appraised, once submitted, and to nobody else.
 */
class HrExtrasController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly HrService $hr, private readonly AuditLogger $audit) {}

    private function visibleMembershipIds(): ?array
    {
        $facilities = $this->tenant->membership()->accessibleFacilityIds();

        return $facilities === null ? null : DB::table('user_facilities')->where('organization_id', $this->tenant->id())->whereIn('facility_id', $facilities)->pluck('membership_id')->unique()->values()->all();
    }

    private function person(string $membershipId): OrganizationMembership
    {
        $m = OrganizationMembership::query()->with('user')->where('status', 'active')->findOrFail($membershipId);
        $visible = $this->visibleMembershipIds();
        abort_if($visible !== null && ! in_array($m->id, $visible, true), 404);

        return $m;
    }

    // ------------------------------------------------------------ public holidays and leave allowances

    public function holidays(Request $request): JsonResponse
    {
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? now()->year;

        return response()->json(['data' => PublicHoliday::query()->whereBetween('holiday_date', ["{$year}-01-01", "{$year}-12-31"])->orderBy('holiday_date')->get()]);
    }

    public function addHoliday(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $data = $request->validate(['holiday_date' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01'], 'name' => ['required', 'string', 'max:120']]);
        try {
            return response()->json(['data' => PublicHoliday::query()->create($data)->refresh()], 201);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['error' => ['code' => 'holiday_exists', 'message' => 'That date is already a public holiday.']], 409);
        }
    }

    public function removeHoliday(string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        PublicHoliday::query()->findOrFail($id)->delete();

        return response()->json(['data' => ['removed' => true]]);
    }

    /** Set a person's yearly allowances, in working days per leave type. A type left out is not capped. */
    public function setEntitlements(Request $request, string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');
        $m = $this->person($membershipId);
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'allowances' => ['required', 'array', 'min:1'],
            'allowances.*' => ['numeric', 'min:0', 'max:366']]);
        $types = ['annual', 'sick', 'maternity', 'paternity', 'study', 'unpaid', 'other'];
        foreach (array_keys($data['allowances']) as $type) {
            abort_unless(in_array($type, $types, true), 422, "Unknown leave type '{$type}'.");
        }
        foreach ($data['allowances'] as $type => $days) {
            LeaveEntitlement::query()->updateOrCreate(['membership_id' => $m->id, 'year' => $data['year'], 'type' => $type], ['days_allowed' => $days]);
        }
        $this->audit->record('leave.entitlements_set', ['entity_type' => 'membership', 'entity_id' => $m->id, 'changes' => ['year' => $data['year'], 'allowances' => $data['allowances']]]);

        return response()->json(['data' => $this->hr->leaveBalance($m->id, (int) $data['year'])]);
    }

    public function staffBalance(Request $request, string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');
        $m = $this->person($membershipId);
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? now()->year;

        return response()->json(['data' => ['year' => (int) $year, 'balances' => $this->hr->leaveBalance($m->id, (int) $year)]]);
    }

    public function myBalance(Request $request): JsonResponse
    {
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? now()->year;

        return response()->json(['data' => ['year' => (int) $year, 'balances' => $this->hr->leaveBalance($this->tenant->membership()->id, (int) $year)]]);
    }

    // ------------------------------------------------------------ training

    public function courses(): JsonResponse
    {
        Gate::authorize('hr.manage');

        return response()->json(['data' => TrainingCourse::query()->orderBy('name')->get()]);
    }

    public function createCourse(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'validity_months' => ['nullable', 'integer', 'between:1,240'], 'mandatory' => ['sometimes', 'boolean']]);
        abort_if(TrainingCourse::query()->where('name', $data['name'])->exists(), 422, 'A course with that name already exists.');

        return response()->json(['data' => TrainingCourse::query()->create($data)->refresh()], 201);
    }

    public function updateCourse(Request $request, string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        $course = TrainingCourse::query()->findOrFail($id);
        $course->update($request->validate(['validity_months' => ['nullable', 'integer', 'between:1,240'], 'mandatory' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean']]));

        return response()->json(['data' => $course->refresh()]);
    }

    public function recordTraining(Request $request, string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');
        $m = $this->person($membershipId);
        $data = $request->validate(['course_id' => ['required', Rule::exists('training_courses', 'id')->where('organization_id', $this->tenant->id())], 'completed_on' => ['required', 'date', 'before_or_equal:today', 'after:2000-01-01'],
            'certificate_ref' => ['nullable', 'string', 'max:100']]);
        $course = TrainingCourse::query()->where('is_active', true)->findOrFail($data['course_id']);
        $done = Carbon::parse($data['completed_on']);
        $record = TrainingRecord::query()->create(['membership_id' => $m->id, 'course_id' => $course->id, 'completed_on' => $done->toDateString(),
            'expires_on' => $course->validity_months ? $done->copy()->addMonthsNoOverflow($course->validity_months)->toDateString() : null, 'certificate_ref' => $data['certificate_ref'] ?? null, 'recorded_by' => $request->user()->id]);

        return response()->json(['data' => $record->refresh()], 201);
    }

    public function staffTraining(string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');

        return response()->json(['data' => $this->trainingFor($this->person($membershipId)->id)]);
    }

    public function myTraining(): JsonResponse
    {
        return response()->json(['data' => $this->trainingFor($this->tenant->membership()->id)]);
    }

    /**
     * Who is missing or out of date on a mandatory course. A person is out of date when their most recent completion has expired. `within_days` also lists
     * those whose certificate expires inside that window (default 60).
     */
    public function compliance(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $within = $request->validate(['within_days' => ['nullable', 'integer', 'between:0,730']])['within_days'] ?? 60;
        $ids = $this->visibleMembershipIds();
        $staff = OrganizationMembership::query()->with('user')->where('status', 'active')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->limit(3000)->get();
        $courses = TrainingCourse::query()->where('is_active', true)->where('mandatory', true)->get();
        $records = TrainingRecord::query()->whereIn('membership_id', $staff->pluck('id'))->whereIn('course_id', $courses->pluck('id'))->orderBy('completed_on')->get()->groupBy(fn ($r) => $r->membership_id.'|'.$r->course_id);

        $gaps = [];
        foreach ($staff as $m) {
            foreach ($courses as $c) {
                $latest = $records->get($m->id.'|'.$c->id)?->last();
                $status = ! $latest ? 'missing' : ($latest->expires_on && $latest->expires_on->lt(now()->startOfDay()) ? 'expired' : ($latest->expires_on && $latest->expires_on->lte(now()->addDays((int) $within)) ? 'expiring' : null));
                if ($status) {
                    $gaps[] = ['membership_id' => $m->id, 'name' => $m->user?->name, 'course_id' => $c->id, 'course' => $c->name, 'status' => $status, 'expires_on' => $latest?->expires_on?->toDateString()];
                }
            }
        }

        return response()->json(['data' => ['mandatory_courses' => $courses->count(), 'staff_checked' => $staff->count(), 'gaps' => $gaps]]);
    }

    // ------------------------------------------------------------ appraisals

    public function createAppraisal(Request $request, string $membershipId): JsonResponse
    {
        Gate::authorize('hr.manage');
        $m = $this->person($membershipId);
        abort_if($m->id === $this->tenant->membership()->id, 403, 'Nobody can appraise themselves.');
        $data = $request->validate(['period_start' => ['required', 'date'], 'period_end' => ['required', 'date', 'after:period_start']]);
        try {
            $a = Appraisal::query()->create($data + ['membership_id' => $m->id, 'appraiser_user_id' => $request->user()->id, 'status' => 'draft']);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['error' => ['code' => 'appraisal_exists', 'message' => 'There is already an appraisal for this person and period.']], 409);
        }

        return response()->json(['data' => $this->appraisal($a)], 201);
    }

    public function updateAppraisal(Request $request, string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        $a = Appraisal::query()->findOrFail($id);
        $this->person($a->membership_id);
        abort_if($a->status !== 'draft', 409, 'Only a draft can be edited.');
        $data = $request->validate(['ratings' => ['sometimes', 'array', 'min:1', 'max:12'], 'ratings.*' => ['integer', 'between:1,5'], 'strengths' => ['nullable', 'string', 'max:3000'],
            'improvement_areas' => ['nullable', 'string', 'max:3000'], 'goals' => ['nullable', 'string', 'max:3000']]);
        if (isset($data['ratings'])) {
            $data['overall'] = round(array_sum($data['ratings']) / count($data['ratings']), 2);
        }
        $a->update($data);

        return response()->json(['data' => $this->appraisal($a->refresh())]);
    }

    public function submitAppraisal(string $id): JsonResponse
    {
        Gate::authorize('hr.manage');
        $a = Appraisal::query()->findOrFail($id);
        $this->person($a->membership_id);
        abort_if($a->status !== 'draft', 409, 'Only a draft can be submitted.');
        abort_if(empty($a->ratings) || empty($a->goals), 422, 'Rate at least one competency and agree goals before submitting.');
        $a->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        $this->audit->record('appraisal.submitted', ['entity_type' => 'appraisal', 'entity_id' => $a->id]);
        Notifier::safely(fn () => ($user = OrganizationMembership::query()->whereKey($a->membership_id)->value('user_id')) && app(Notifier::class)->toUser($user, 'appraisal', 'Your appraisal is ready to read', 'Open My work to read it.', 'appraisal', $a->id));

        return response()->json(['data' => $this->appraisal($a->refresh())]);
    }

    public function appraisals(Request $request): JsonResponse
    {
        Gate::authorize('hr.manage');
        $f = $request->validate(['membership_id' => ['nullable', 'string', 'size:26'], 'status' => ['nullable', Rule::in(['draft', 'submitted', 'acknowledged'])]]);
        $q = Appraisal::query()->orderByDesc('period_end');
        if (($ids = $this->visibleMembershipIds()) !== null) {
            $q->whereIn('membership_id', $ids);
        }
        isset($f['membership_id']) && $q->where('membership_id', $f['membership_id']);
        isset($f['status']) && $q->where('status', $f['status']);
        $this->audit->record('appraisals.listed', ['entity_type' => 'appraisal', 'entity_id' => 'list']);

        return response()->json(['data' => $this->appraisalsWithNames($q->limit(100)->get())]);
    }

    public function myAppraisals(): JsonResponse
    {
        $rows = Appraisal::query()->where('membership_id', $this->tenant->membership()->id)->whereIn('status', ['submitted', 'acknowledged'])->orderByDesc('period_end')->get();

        return response()->json(['data' => $this->appraisalsWithNames($rows)]);
    }

    public function acknowledgeAppraisal(Request $request, string $id): JsonResponse
    {
        $a = Appraisal::query()->where('membership_id', $this->tenant->membership()->id)->findOrFail($id);   // only your own
        $comment = $request->validate(['comment' => ['nullable', 'string', 'max:2000']])['comment'] ?? null;
        abort_if($a->status !== 'submitted', 409, 'This appraisal is not waiting for your acknowledgement.');
        $a->forceFill(['status' => 'acknowledged', 'acknowledged_at' => now(), 'staff_comment' => $comment])->save();

        return response()->json(['data' => $this->appraisal($a->refresh())]);
    }

    // ------------------------------------------------------------ helpers

    private function trainingFor(string $membershipId): array
    {
        $courses = TrainingCourse::query()->get()->keyBy('id');

        return TrainingRecord::query()->where('membership_id', $membershipId)->orderByDesc('completed_on')->get()->map(fn ($r) => $r->only(['id', 'course_id', 'certificate_ref']) + [
            'course' => $courses[$r->course_id]->name ?? null, 'completed_on' => $r->completed_on->toDateString(), 'expires_on' => $r->expires_on?->toDateString(),
            'status' => match (true) {
                $r->expires_on === null => 'current',
                $r->expires_on->lt(now()->startOfDay()) => 'expired',
                $r->expires_on->lte(now()->addDays(StaffBook::SOON)) => 'expiring',
                default => 'current',
            }])->all();
    }

    private function appraisalsWithNames(\Illuminate\Support\Collection $rows): \Illuminate\Support\Collection
    {
        $people = OrganizationMembership::query()->with('user')->whereIn('id', $rows->pluck('membership_id')->unique())->get()->mapWithKeys(fn ($m) => [$m->id => $m->user?->name]);
        $by = \App\Models\User::query()->whereIn('id', $rows->pluck('appraiser_user_id')->unique())->pluck('name', 'id');

        return $rows->map(fn ($a) => $this->appraisal($a) + ['name' => $people[$a->membership_id] ?? null, 'appraiser_name' => $by[$a->appraiser_user_id] ?? null]);
    }

    private function appraisal(Appraisal $a): array
    {
        return ['id' => $a->id, 'membership_id' => $a->membership_id, 'period_start' => $a->period_start->toDateString(), 'period_end' => $a->period_end->toDateString(), 'appraiser_user_id' => $a->appraiser_user_id,
            'ratings' => $a->ratings, 'overall' => $a->overall, 'strengths' => $a->strengths, 'improvement_areas' => $a->improvement_areas, 'goals' => $a->goals, 'status' => $a->status,
            'submitted_at' => $a->submitted_at, 'acknowledged_at' => $a->acknowledged_at, 'staff_comment' => $a->staff_comment];
    }
}
