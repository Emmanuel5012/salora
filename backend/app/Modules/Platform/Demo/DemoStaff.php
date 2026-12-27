<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\Appraisal;
use App\Modules\Operations\Models\LeaveEntitlement;
use App\Modules\Operations\Models\LeaveRequest;
use App\Modules\Operations\Models\PublicHoliday;
use App\Modules\Operations\Models\Shift;
use App\Modules\Operations\Models\StaffProfile;
use App\Modules\Operations\Models\TrainingCourse;
use App\Modules\Operations\Models\TrainingRecord;
use App\Modules\Operations\Services\HrService;
use App\Modules\Platform\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The people of the demo hospital as its HR office sees them: a roster for this week and the next, who has come to work today, leave at every step, licences
 * and certificates that need a look, and appraisals. Everything about them is invented.
 */
class DemoStaff
{
    /** Who does what: name => [job title, kind of contract, years here, licensing body, days until the licence ends]. */
    private const PEOPLE = [
        'Hospital Administrator' => ['Hospital Manager', 'permanent', 6, null, null],
        'Doctor' => ['Consultant Physician', 'permanent', 5, 'MDCN', 400],
        'Nurse' => ['Senior Nursing Officer', 'permanent', 4, 'NMCN', 38],
        'Night Nurse' => ['Nursing Officer', 'permanent', 2, 'NMCN', 210],
        'Surgeon' => ['Consultant Surgeon', 'permanent', 7, 'MDCN', 320],
        'Nurse Anaesthetist' => ['Nurse Anaesthetist', 'permanent', 3, 'NMCN', 150],
        'Pharmacist' => ['Pharmacist', 'permanent', 3, 'PCN', -12],
        'Laboratory Scientist' => ['Medical Laboratory Scientist', 'permanent', 3, 'MLSCN', 250],
        'Radiologist' => ['Consultant Radiologist', 'contract', 1, 'MDCN', 300],
        'Human Resources Officer' => ['HR Officer', 'permanent', 4, null, null],
        'Accountant' => ['Accountant', 'permanent', 5, null, null],
        'Cashier' => ['Cashier', 'permanent', 2, null, null],
        'Receptionist' => ['Front Desk Officer', 'contract', 1, null, null],
    ];

    /** The roster: name => [kind, begins at, hours, days of the week (1 is Monday)]. Somebody is there every day. */
    private const ROSTER = [
        'Doctor' => ['day', 8, 8, [1, 2, 4, 5, 7]],
        'Nurse' => ['day', 7, 8, [1, 2, 3, 6, 7]],
        'Night Nurse' => ['night', 19, 12, [1, 3, 4, 5, 7]],
        'Pharmacist' => ['day', 8, 8, [1, 3, 4, 5, 6]],
        'Laboratory Scientist' => ['day', 8, 8, [1, 2, 3, 5, 7]],
        'Receptionist' => ['day', 7, 8, [1, 2, 4, 6, 7]],
        'Radiologist' => ['on_call', 9, 10, [2, 4, 6]],
        'Surgeon' => ['day', 8, 8, [1, 2, 3, 5, 6]],
        'Nurse Anaesthetist' => ['day', 8, 8, [1, 2, 3, 5, 6]],
    ];

    /** Leave: name => [kind, begins in how many days, ends, why, how it is decided, the note]. */
    private const LEAVE = [
        'Cashier' => ['annual', -2, 4, 'Visiting family (invented)', 'approve', null],
        'Nurse' => ['annual', 8, 12, 'Sister\'s wedding (invented)', null, null],
        'Pharmacist' => ['study', 16, 16, 'Examination (invented)', null, null],
        'Receptionist' => ['annual', 9, 11, 'Travelling (invented)', 'reject', 'Two others are away that week. The week after is possible. (invented)'],
        'Doctor' => ['annual', 24, 30, 'Holiday (invented)', 'approve', null],
    ];

    /** Courses: name => [months a certificate holds, everybody needs it]. */
    private const COURSES = ['Basic life support' => [12, true], 'Infection prevention' => [12, true], 'Fire safety' => [24, true], 'Wound care' => [null, false]];

    /** What is not as it should be: name => course => days until the certificate ends, null when the course was never done. */
    private const GAPS = ['Receptionist' => ['Basic life support' => null], 'Nurse' => ['Basic life support' => 25], 'Cashier' => ['Fire safety' => -20]];

    /** The public holidays of Nigeria that fall on the same date every year. */
    private const HOLIDAYS = ['01-01' => 'New Year\'s Day', '05-01' => 'Workers\' Day', '06-12' => 'Democracy Day', '10-01' => 'Independence Day', '12-25' => 'Christmas Day', '12-26' => 'Boxing Day'];

    private Facility $facility;

    /** @var array<string, User> */
    private array $staff;

    /** @var array<string, string> membership by name */
    private array $member;

    private CarbonImmutable $today;

    public function __construct(private readonly HrService $hr) {}

    /**
     * @param  array<string, User>  $staff
     * @param  callable(string, callable): void  $part
     */
    public function load(Facility $facility, array $staff, CarbonImmutable $today, callable $part): void
    {
        [$this->facility, $this->staff] = [$facility, $staff];
        // Weekdays and hours are those of the hospital, not of the server.
        $this->today = $today->setTimezone($facility->timezone ?: Organization::query()->find($facility->organization_id)->timezone);
        $ids = OrganizationMembership::query()->where('status', 'active')->whereIn('user_id', array_map(fn (User $u) => $u->id, $staff))->pluck('id', 'user_id');
        $this->member = array_filter(array_map(fn (User $u) => $ids[$u->id] ?? null, $staff));

        $part('Staff records', $this->records(...));
        $part('Public holidays', $this->holidays(...));
        $part('Leave', $this->leave(...));
        $part('Roster', $this->roster(...));
        $part('Clocking in', $this->clock(...));
        $part('Training', $this->training(...));
        $part('Appraisals', $this->appraisals(...));
    }

    private function records(): void
    {
        foreach (self::PEOPLE as $who => [$title, $contract, $years, $body, $days]) {
            if (! $id = $this->member[$who] ?? null) {
                continue;
            }
            $licence = $body ? ['licence_body' => $body, 'licence_number' => 'DEMO-'.strtoupper(substr(md5($who), 0, 6)), 'licence_expires_on' => $this->today->addDays($days)->toDateString()] : [];
            $p = StaffProfile::query()->firstOrCreate(['membership_id' => $id], ['job_title' => $title, 'employment_type' => $contract, 'hired_on' => $this->today->subYears($years)->startOfMonth()->toDateString()] + $licence);
            // The licence that ends soon still ends soon when the demo is loaded again months later, unless a visitor wrote another one.
            $licence && ! $p->wasRecentlyCreated && $p->licence_number === $licence['licence_number'] && $p->update($licence);
        }
        foreach ([$this->today->year, $this->today->year + 1] as $year) {
            foreach ($this->member as $id) {
                foreach (['annual' => 20, 'sick' => 10] as $type => $allowed) {
                    LeaveEntitlement::query()->firstOrCreate(['membership_id' => $id, 'year' => $year, 'type' => $type], ['days_allowed' => $allowed]);
                }
            }
        }
    }

    private function holidays(): void
    {
        foreach ([$this->today->year, $this->today->year + 1] as $year) {
            foreach (self::HOLIDAYS as $day => $name) {
                PublicHoliday::query()->whereDate('holiday_date', "{$year}-{$day}")->exists() || PublicHoliday::query()->create(['holiday_date' => "{$year}-{$day}", 'name' => $name]);
            }
        }
    }

    private function leave(): void
    {
        foreach (self::LEAVE as $who => [$type, $from, $to, $why, $decision, $note]) {
            $id = $this->member[$who] ?? null;
            if (! $id || LeaveRequest::query()->where('membership_id', $id)->whereDate('ends_on', '>=', $this->today->toDateString())->exists()) {
                continue;
            }
            $l = $this->as($who, fn () => $this->hr->requestLeave($id, ['type' => $type, 'starts_on' => $this->today->addDays($from)->toDateString(), 'ends_on' => $this->today->addDays($to)->toDateString(), 'reason' => $why]));
            $decision && $this->as('Human Resources Officer', fn (User $by) => $this->hr->decideLeave($l->id, $decision === 'approve', $note, $by, $this->member['Human Resources Officer']));
        }
    }

    /** From Monday of this week to two weeks from now, so that leave somebody asks for falls on planned shifts. A day somebody has a shift on already, or had one that was cancelled, is left as it is. */
    private function roster(): void
    {
        $monday = $this->today->startOfWeek(CarbonImmutable::MONDAY);
        foreach (self::ROSTER as $who => [$kind, $hour, $hours, $days]) {
            if (! $id = $this->member[$who] ?? null) {
                continue;
            }
            $had = Shift::query()->where('membership_id', $id)->where('starts_at', '>=', $monday->utc())->pluck('starts_at')->map(fn ($t) => $t->copy()->setTimezone($this->today->getTimezone())->toDateString())->all();
            $times = [];
            for ($day = $monday; $day->lte($this->today->addDays(14)); $day = $day->addDay()) {
                if (in_array($day->dayOfWeekIso, $days, true) && ! in_array($day->toDateString(), $had, true)) {
                    $starts = $day->setTime($hour, 0);
                    $times[] = ['starts_at' => $starts->toIso8601String(), 'ends_at' => $starts->addHours($hours)->toIso8601String()];
                }
            }
            $times && $this->as('Human Resources Officer', fn (User $by) => $this->hr->plan($this->facility->id, $id, $kind, $times, $by));
        }
    }

    /** Whose shift has begun has clocked in, except one who is late. The accountant is there without a shift. */
    private function clock(): void
    {
        $shifts = Shift::query()->whereIn('membership_id', $this->member)->where('status', 'planned')->where('starts_at', '<=', now())->where('ends_at', '>', $this->today->utc())->orderBy('starts_at')->get();
        $late = collect(['Laboratory Scientist', 'Receptionist'])->map(fn ($who) => $this->member[$who] ?? null)->first(fn ($id) => $id && $shifts->contains('membership_id', $id));
        foreach ($shifts as $s) {
            $s->membership_id !== $late && $this->present($s->membership_id, CarbonImmutable::parse($s->starts_at)->subMinutes(6), CarbonImmutable::parse($s->ends_at)->addMinutes(9));
        }
        $accountant = $this->member['Accountant'] ?? null;
        $accountant && $this->present($accountant, $this->today->setTime(8, 20), $this->today->setTime(17, 5));
    }

    private function present(string $id, CarbonImmutable $in, CarbonImmutable $out): void
    {
        if ($in->isFuture()) {
            return;
        }
        // What is written in this book cannot be changed: a day that has an event is left alone.
        $last = DB::table('attendance_events')->where('membership_id', $id)->orderByDesc('id')->first();
        if (! $last || ($came = CarbonImmutable::parse($last->occurred_at, 'UTC'))->lt($in->subHours(3))) {
            if ($last?->event === 'in' && $came->gt($in->subHours(23))) {
                $this->hr->clock($id, $this->facility->id, 'out', $came->addHours(9)->min($in->subHour()));       // forgot to clock out the day before
            }
            $this->hr->clock($id, $this->facility->id, 'in', $in);
            $out->isPast() && $this->hr->clock($id, $this->facility->id, 'out', $out);
        }
    }

    private function training(): void
    {
        $by = $this->staff['Human Resources Officer']->id;
        foreach (self::COURSES as $name => [$months, $needed]) {
            $course = TrainingCourse::query()->firstOrCreate(['name' => $name], ['validity_months' => $months, 'mandatory' => $needed]);
            foreach ($needed ? $this->member : array_intersect_key($this->member, ['Nurse' => 1]) as $who => $id) {
                $days = self::GAPS[$who][$name] ?? 160;
                if ((array_key_exists($name, self::GAPS[$who] ?? []) && self::GAPS[$who][$name] === null) || TrainingRecord::query()->where('membership_id', $id)->where('course_id', $course->id)->exists()) {
                    continue;
                }
                $ends = $months ? $this->today->addDays($days) : null;
                TrainingRecord::query()->create(['membership_id' => $id, 'course_id' => $course->id, 'completed_on' => ($ends?->subMonthsNoOverflow($months) ?? $this->today->subDays(90))->toDateString(),
                    'expires_on' => $ends?->toDateString(), 'certificate_ref' => null, 'recorded_by' => $by]);
            }
        }
    }

    /** One that was read and answered, one that waits to be read, one that is still being written. */
    private function appraisals(): void
    {
        $year = $this->today->year - 1;
        $by = $this->staff['Human Resources Officer']->id;
        foreach ([
            'Nurse' => ['acknowledged', ['Knowledge of the work' => 5, 'Teamwork' => 4, 'Reliability' => 5], 'Calm on busy nights, teaches the new nurses. (invented)', 'Finish notes before the end of the shift. (invented)', 'Lead the ward meeting once a month. (invented)'],
            'Doctor' => ['submitted', ['Knowledge of the work' => 5, 'Teamwork' => 4, 'Reliability' => 4], 'Patients feel listened to. (invented)', 'Sign notes on the same day. (invented)', 'Take part in two courses this year. (invented)'],
            'Pharmacist' => ['draft', ['Knowledge of the work' => 4, 'Teamwork' => 4], 'Keeps the stock in order. (invented)', null, null],
        ] as $who => [$status, $ratings, $strengths, $areas, $goals]) {
            $id = $this->member[$who] ?? null;
            if (! $id || Appraisal::query()->where('membership_id', $id)->exists()) {
                continue;
            }
            $a = Appraisal::query()->create(['membership_id' => $id, 'appraiser_user_id' => $by, 'period_start' => "{$year}-01-01", 'period_end' => "{$year}-12-31", 'status' => 'draft',
                'ratings' => $ratings, 'overall' => round(array_sum($ratings) / count($ratings), 2), 'strengths' => $strengths, 'improvement_areas' => $areas, 'goals' => $goals]);
            $status !== 'draft' && $a->forceFill(['status' => $status, 'submitted_at' => $this->today->subDays(20)] + ($status === 'acknowledged' ? ['acknowledged_at' => $this->today->subDays(18), 'staff_comment' => 'Agreed, thank you. (invented)'] : []))->save();
        }
    }

    private function as(string $role, callable $step): mixed
    {
        $before = auth()->user();
        auth()->setUser($this->staff[$role]);
        try {
            return $step($this->staff[$role]);
        } finally {
            $before ? auth()->setUser($before) : auth()->forgetUser();
        }
    }
}
