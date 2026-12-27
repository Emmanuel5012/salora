<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Models\LeaveRequest;
use App\Modules\Operations\Models\Shift;
use App\Modules\Operations\Models\StaffProfile;
use App\Modules\Platform\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Staff as the people who plan with them read them: names in place of ids, who is here, who is away, and what has to be decided. */
class StaffBook
{
    /** A licence or a certificate that ends within this many days is worth a look now: renewing one takes weeks. */
    public const SOON = 60;

    public function __construct(private readonly TenantContext $tenant, private readonly HrService $hr) {}

    /** The start of the hospital's own day. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(Organization::query()->find($this->tenant->requireId())?->timezone ?: config('app.timezone'))->startOfDay();
    }

    /** Everybody who works here, also those nobody has written a job title for yet. The licence number is on the page of one person only. */
    public function people(?array $ids): Collection
    {
        $people = OrganizationMembership::query()->with('user.roles')->where('status', 'active')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->limit(3000)->get()->filter(fn ($m) => $m->user);

        return $this->rows($people)->sortBy(fn ($r) => mb_strtolower($r['name']))->values();
    }

    /** @param Collection<int, OrganizationMembership> $people with user.roles */
    private function rows(Collection $people): Collection
    {
        $ids = $people->pluck('id');
        $profiles = StaffProfile::query()->whereIn('membership_id', $ids)->get()->keyBy('membership_id');
        $here = $this->here($ids);
        $away = $this->away($ids);
        $today = $this->today();
        $soon = $today->addDays(self::SOON)->toDateString();
        $today = $today->toDateString();
        $next = Shift::query()->whereIn('membership_id', $ids)->where('status', 'planned')->where('ends_at', '>=', now())->where('starts_at', '<=', now()->addDays(60))->orderBy('starts_at')->get()->unique('membership_id')->keyBy('membership_id');

        return $people->map(function ($m) use ($profiles, $here, $away, $next, $today, $soon) {
            $p = $profiles->get($m->id);
            $ends = $p?->licence_expires_on?->toDateString();
            $shift = $next->get($m->id);

            return ['membership_id' => $m->id, 'name' => $m->user->name, 'roles' => $m->user->roles->pluck('name')->values(), 'has_profile' => $p !== null,
                'job_title' => $p?->job_title, 'department_id' => $p?->department_id, 'employment_type' => $p?->employment_type, 'hired_on' => $p?->hired_on?->toDateString(),
                'licence_body' => $p?->licence_body, 'licence_expires_on' => $ends, 'licence_expired' => $ends !== null && $ends < $today,
                'licence_ends_soon' => $ends !== null && $ends >= $today && $ends <= $soon, 'here_since' => $here[$m->id]['at'] ?? null, 'on_leave_until' => $away[$m->id] ?? null,
                'next_shift' => $shift ? ['starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at, 'kind' => $shift->kind] : null];
        });
    }

    public function one(OrganizationMembership $m, OrganizationMembership $reader): array
    {
        $p = StaffProfile::query()->where('membership_id', $m->id)->first();

        return $this->rows(collect([$m->load('user.roles')]))->first() + [
            'licence_number' => $p?->licence_number,
            'department' => $p?->department_id ? DB::table('departments')->where('organization_id', $this->tenant->requireId())->where('id', $p->department_id)->value('name') : null,
            'facilities' => $this->places(($f = $m->accessibleFacilityIds()) === null ? null : collect($f))->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'is_you' => $m->id === $reader->id];
    }

    /** @param Collection<int, Shift> $shifts */
    public function shifts(Collection $shifts): Collection
    {
        $names = $this->names($shifts->pluck('membership_id'));
        $jobs = StaffProfile::query()->whereIn('membership_id', $shifts->pluck('membership_id')->unique())->pluck('job_title', 'membership_id');
        $places = $this->places($shifts->pluck('facility_id'));
        $leaves = LeaveRequest::query()->whereIn('membership_id', $shifts->pluck('membership_id')->unique())->where('status', 'approved')->get()->groupBy('membership_id');
        $zone = $this->today()->getTimezone();

        return $shifts->map(fn (Shift $s) => $s->toArray() + ['name' => $names[$s->membership_id] ?? null, 'job_title' => $jobs[$s->membership_id] ?? null, 'facility_name' => $places[$s->facility_id] ?? null,
            // Leave that was approved after the shift was planned: somebody else has to be found.
            'on_leave' => $s->status === 'planned' && ($leaves[$s->membership_id] ?? collect())->contains(fn ($l) => $this->during($s, $l, $zone))])->values();
    }

    /** By the days of the hospital, not of the server. */
    private function during(Shift $s, LeaveRequest $l, \DateTimeZone $zone): bool
    {
        return $s->starts_at->copy()->setTimezone($zone)->toDateString() <= $l->ends_on->toDateString() && $s->ends_at->copy()->setTimezone($zone)->toDateString() >= $l->starts_on->toDateString();
    }

    /** What somebody needs to decide about leave: how many working days, how many planned shifts fall into it, and what is left of the yearly allowance. */
    public function leave(Collection $requests, OrganizationMembership $reader): Collection
    {
        $names = $this->names($requests->pluck('membership_id'));
        $deciders = User::query()->whereIn('id', $requests->pluck('decided_by')->filter()->unique())->pluck('name', 'id');
        $open = $requests->whereIn('status', ['requested', 'approved']);
        $zone = $this->today()->getTimezone();
        $shifts = $open->isEmpty() ? collect() : Shift::query()->whereIn('membership_id', $open->pluck('membership_id')->unique())->where('status', 'planned')
            ->where('starts_at', '<', $open->max('ends_on')->copy()->addDays(2))->where('ends_at', '>', $open->min('starts_on')->copy()->subDay())->get()->groupBy('membership_id');

        return $requests->map(fn (LeaveRequest $l) => $l->toArray() + ['name' => $names[$l->membership_id] ?? null, 'mine' => $l->membership_id === $reader->id, 'decided_by_name' => $deciders[$l->decided_by] ?? null,
            'working_days' => $this->hr->workingDays($l->starts_on->copy(), $l->ends_on->copy()),
            'clashing_shifts' => in_array($l->status, ['requested', 'approved'], true) ? ($shifts[$l->membership_id] ?? collect())->filter(fn ($s) => $this->during($s, $l, $zone))->count() : 0,
            // This request is among the pending days already.
            'allowance' => $l->status === 'requested' ? ($this->hr->leaveBalance($l->membership_id, $l->starts_on->year)[$l->type] ?? null) : null])->values();
    }

    /**
     * One day at a place: who is planned and whether they have clocked in, who is here without a shift, and who is away.
     *
     * @param  array<int, string>|null  $facilities  the places the reader works at, null for all of them
     */
    public function day(?array $facilities, ?array $people): array
    {
        $from = $this->today();
        $till = $from->addDay();
        $shifts = Shift::query()->where('status', 'planned')->where('starts_at', '<', $till->utc())->where('ends_at', '>', $from->utc())->when($facilities !== null, fn ($q) => $q->whereIn('facility_id', $facilities))->orderBy('starts_at')->limit(500)->get();
        $events = $this->events($shifts->pluck('membership_id')->unique(), $from->subDay()->utc());
        $planned = $this->shifts($shifts)->map(function (array $s) use ($events) {
            [$in, $out] = $this->clocked($events[$s['membership_id']] ?? collect(), CarbonImmutable::parse($s['starts_at']), CarbonImmutable::parse($s['ends_at']));

            return $s + ['in_at' => $in, 'out_at' => $out];
        });
        $here = $this->here(null);
        $names = $this->names(array_keys($here));
        $extra = collect($here)->filter(fn ($h, $id) => ($facilities === null || in_array($h['facility_id'], $facilities, true)) && ! $planned->contains(fn ($s) => $s['membership_id'] === $id && $s['in_at']))
            ->map(fn ($h, $id) => ['membership_id' => $id, 'name' => $names[$id] ?? null, 'in_at' => $h['at'], 'facility_id' => $h['facility_id']])->values();
        $away = $this->away($people === null ? null : collect($people));
        $gone = $this->names(array_keys($away));

        return ['date' => $from->toDateString(), 'planned' => $planned, 'also_here' => $extra,
            'on_leave' => collect($away)->map(fn ($until, $id) => ['membership_id' => $id, 'name' => $gone[$id] ?? null, 'until' => $until])->sortBy('name')->values()];
    }

    /** The clock events that belong to a shift: from two hours before it begins, so that somebody who is early counts. */
    private function clocked(Collection $events, CarbonImmutable $starts, CarbonImmutable $ends): array
    {
        $in = $events->first(fn ($e) => $e->event === 'in' && CarbonImmutable::parse($e->occurred_at)->between($starts->subHours(2), $ends));
        $out = $in ? $events->first(fn ($e) => $e->event === 'out' && $e->id > $in->id) : null;

        return [$in ? CarbonImmutable::parse($in->occurred_at) : null, $out ? CarbonImmutable::parse($out->occurred_at) : null];
    }

    /** Whether somebody is clocked in, and their last two weeks. */
    public function clock(string $membershipId): array
    {
        $here = $this->here(collect([$membershipId]))[$membershipId] ?? null;
        $events = $this->events(collect([$membershipId]), CarbonImmutable::now()->subDays(14))[$membershipId] ?? collect();
        $places = $this->places($events->pluck('facility_id'));

        return ['here_since' => $here['at'] ?? null, 'facility_id' => $here['facility_id'] ?? null,
            'events' => $this->attendance($events->sortByDesc('id')->values(), $places)];
    }

    public function attendance(Collection $events, ?Collection $places = null): Collection
    {
        $names = $this->names($events->pluck('membership_id'));
        $places ??= $this->places($events->pluck('facility_id'));

        return $events->map(fn ($e) => ['membership_id' => $e->membership_id, 'name' => $names[$e->membership_id] ?? null, 'facility_id' => $e->facility_id, 'facility_name' => $places[$e->facility_id] ?? null,
            'event' => $e->event, 'occurred_at' => CarbonImmutable::parse($e->occurred_at)])->values();
    }

    /** @return Collection<string, Collection> by person, the earliest first */
    private function events(Collection $ids, CarbonImmutable $since): Collection
    {
        return DB::table('attendance_events')->where('organization_id', $this->tenant->requireId())->whereIn('membership_id', $ids)->where('occurred_at', '>=', $since)->orderBy('id')->get()->groupBy('membership_id');
    }

    /** Who is clocked in now. The same rule as when somebody clocks: after a day a forgotten "in" no longer counts. @return array<string, array{at: CarbonImmutable, facility_id: string}> */
    private function here(?Collection $ids): array
    {
        return DB::table('attendance_events')->where('organization_id', $this->tenant->requireId())->when($ids !== null, fn ($q) => $q->whereIn('membership_id', $ids))->where('occurred_at', '>', now()->subDay())->orderBy('id')->get()
            ->keyBy('membership_id')->filter(fn ($e) => $e->event === 'in')->map(fn ($e) => ['at' => CarbonImmutable::parse($e->occurred_at), 'facility_id' => $e->facility_id])->all();
    }

    /** @return array<string, string> who is on approved leave today, and the last day of it. Never which kind of leave: that is for the page where it is decided. */
    private function away(?Collection $ids): array
    {
        $today = $this->today()->toDateString();

        return LeaveRequest::query()->when($ids !== null, fn ($q) => $q->whereIn('membership_id', $ids))->where('status', 'approved')->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)->get()
            ->mapWithKeys(fn ($l) => [$l->membership_id => $l->ends_on->toDateString()])->all();
    }

    /** @return Collection<string, string> names by membership */
    public function names(iterable $ids): Collection
    {
        return OrganizationMembership::query()->with('user')->whereIn('id', collect($ids)->filter()->unique()->values())->get()->mapWithKeys(fn ($m) => [$m->id => $m->user?->name]);
    }

    /** @return Collection<string, string> names of places; null for all of them */
    private function places(?Collection $ids): Collection
    {
        return Facility::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids->unique()->values()))->orderBy('name')->pluck('name', 'id');
    }
}
