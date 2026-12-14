<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Operations\Exceptions\OperationsException;
use App\Modules\Operations\Models\LeaveRequest;
use App\Modules\Operations\Models\Shift;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class HrService
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** Serialises everything we do for one person (rosters, leave, clock events) so overlap checks cannot race. */
    private function lockPerson(string $membershipId): OrganizationMembership
    {
        $m = OrganizationMembership::query()->where('status', 'active')->whereKey($membershipId)->lockForUpdate()->first();
        if (! $m) {
            throw new OperationsException('invalid_staff', 'That person is not an active member of staff.', 404);
        }

        return $m;
    }

    public function createShift(string $facilityId, string $membershipId, string $start, string $end, string $kind): Shift
    {
        $s = \Carbon\Carbon::parse($start)->utc();
        $e = \Carbon\Carbon::parse($end)->utc();
        if ($e->lte($s) || $s->diffInHours($e) > 24) {
            throw new OperationsException('invalid_time', 'A shift must end after it starts and last at most 24 hours.', 422);
        }

        return DB::transaction(function () use ($facilityId, $membershipId, $s, $e, $kind) {
            $m = $this->lockPerson($membershipId);
            if (! $m->canAccessFacility($facilityId)) {
                throw new OperationsException('invalid_staff', 'That person does not work at this facility.', 422);
            }
            if (Shift::query()->where('membership_id', $membershipId)->where('status', 'planned')->where('starts_at', '<', $e)->where('ends_at', '>', $s)->exists()) {
                throw new OperationsException('shift_overlap', 'This person already has a shift at that time.', 409);
            }
            if (LeaveRequest::query()->where('membership_id', $membershipId)->where('status', 'approved')->where('starts_on', '<=', $e->toDateString())->where('ends_on', '>=', $s->toDateString())->exists()) {
                throw new OperationsException('on_leave', 'This person is on approved leave on that date.', 409);
            }
            $shift = new Shift(['facility_id' => $facilityId, 'membership_id' => $membershipId, 'starts_at' => $s, 'ends_at' => $e, 'kind' => $kind]);
            $shift->status = 'planned';
            $shift->save();

            return $shift->refresh();
        });
    }

    public function requestLeave(string $membershipId, array $d): LeaveRequest
    {
        return DB::transaction(function () use ($membershipId, $d) {
            $this->lockPerson($membershipId);
            if (LeaveRequest::query()->where('membership_id', $membershipId)->whereIn('status', ['requested', 'approved'])->where('starts_on', '<=', $d['ends_on'])->where('ends_on', '>=', $d['starts_on'])->exists()) {
                throw new OperationsException('leave_overlap', 'You already have leave requested or approved in that period.', 409);
            }
            $this->assertWithinEntitlement($membershipId, $d['type'], \Illuminate\Support\Carbon::parse($d['starts_on']), \Illuminate\Support\Carbon::parse($d['ends_on']));
            $l = new LeaveRequest(['membership_id' => $membershipId, 'type' => $d['type'], 'starts_on' => $d['starts_on'], 'ends_on' => $d['ends_on'], 'reason' => $d['reason'] ?? null]);
            $l->status = 'requested';
            $l->save();

            return $l->refresh();
        });
    }

    /** Monday to Friday, less the hospital's public holidays, between two dates (both included). */
    public function workingDays(\Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $to): int
    {
        if ($to->lt($from)) {
            return 0;
        }
        $holidays = DB::table('public_holidays')->where('organization_id', $this->tenant->requireId())->whereBetween('holiday_date', [$from->toDateString(), $to->toDateString()])->pluck('holiday_date')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $n = 0;
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            if (! $d->isWeekend() && ! in_array($d->toDateString(), $holidays, true)) {
                $n++;
            }
        }

        return $n;
    }

    /** Working days of a leave period that fall inside one calendar year. */
    private function daysInYear(\Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $to, int $year): int
    {
        $start = $from->copy()->max(\Illuminate\Support\Carbon::create($year, 1, 1));
        $end = $to->copy()->min(\Illuminate\Support\Carbon::create($year, 12, 31));

        return $this->workingDays($start, $end);
    }

    /**
     * Refuse a request that would take the person over their yearly allowance for that leave type. Only types with an entitlement row are capped; leave
     * spanning New Year is counted year by year. Requested and approved leave both count, so two pending requests cannot together exceed the allowance.
     */
    private function assertWithinEntitlement(string $membershipId, string $type, \Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $to, ?string $exceptLeaveId = null): void
    {
        for ($year = $from->year; $year <= $to->year; $year++) {
            $allowed = DB::table('leave_entitlements')->where('organization_id', $this->tenant->requireId())->where('membership_id', $membershipId)->where('year', $year)->where('type', $type)->value('days_allowed');
            if ($allowed === null) {
                continue;
            }
            $used = 0;
            LeaveRequest::query()->where('membership_id', $membershipId)->where('type', $type)->whereIn('status', ['requested', 'approved'])->when($exceptLeaveId, fn ($q) => $q->where('id', '!=', $exceptLeaveId))
                ->where('starts_on', '<=', "{$year}-12-31")->where('ends_on', '>=', "{$year}-01-01")->get()->each(function ($l) use (&$used, $year) {
                    $used += $this->daysInYear($l->starts_on->copy(), $l->ends_on->copy(), $year);
                });
            $asking = $this->daysInYear($from, $to, $year);
            if ($used + $asking > (float) $allowed) {
                throw new OperationsException('insufficient_balance', "That would use {$asking} working day(s) of {$type} leave in {$year}, but only ".max(0, (float) $allowed - $used).' of '.(float) $allowed.' remain.', 409,
                    ['year' => $year, 'allowed' => (float) $allowed, 'used_or_pending' => $used, 'requested' => $asking]);
            }
        }
    }

    /** @return array<string, array{allowed: float, approved: float, pending: float, remaining: float}> per leave type that has an allowance for the year */
    public function leaveBalance(string $membershipId, int $year): array
    {
        $out = [];
        foreach (DB::table('leave_entitlements')->where('organization_id', $this->tenant->requireId())->where('membership_id', $membershipId)->where('year', $year)->get() as $e) {
            $sum = ['approved' => 0, 'requested' => 0];
            LeaveRequest::query()->where('membership_id', $membershipId)->where('type', $e->type)->whereIn('status', ['requested', 'approved'])
                ->where('starts_on', '<=', "{$year}-12-31")->where('ends_on', '>=', "{$year}-01-01")->get()
                ->each(function ($l) use (&$sum, $year) {
                    $sum[$l->status] += $this->daysInYear($l->starts_on->copy(), $l->ends_on->copy(), $year);
                });
            $out[$e->type] = ['allowed' => (float) $e->days_allowed, 'approved' => (float) $sum['approved'], 'pending' => (float) $sum['requested'], 'remaining' => (float) $e->days_allowed - $sum['approved'] - $sum['requested']];
        }

        return $out;
    }

    /** @return array{0: LeaveRequest, 1: int} the request and how many planned shifts now clash with approved leave */
    public function decideLeave(string $leaveId, bool $approve, ?string $note, User $actor, string $actorMembershipId): array
    {
        return DB::transaction(function () use ($leaveId, $approve, $note, $actor, $actorMembershipId) {
            $owner = LeaveRequest::query()->whereKey($leaveId)->value('membership_id');
            abort_if($owner === null, 404);
            $this->lockPerson($owner);                                // same lock as rostering, so approval and a new shift cannot race
            $l = LeaveRequest::query()->whereKey($leaveId)->lockForUpdate()->firstOrFail();
            if ($l->status !== 'requested') {
                throw new OperationsException('leave_decided', 'This leave request was already decided.', 409);
            }
            if ($l->membership_id === $actorMembershipId) {
                throw new OperationsException('self_approval', 'Nobody can decide their own leave.', 403);
            }
            $l->status = $approve ? 'approved' : 'rejected';
            $l->decided_by = $actor->id;
            $l->decided_at = now();
            $l->decision_note = $note;
            $l->save();
            $clashes = $approve ? Shift::query()->where('membership_id', $l->membership_id)->where('status', 'planned')
                ->whereRaw('date(starts_at) <= ?', [$l->ends_on->toDateString()])->whereRaw('date(ends_at) >= ?', [$l->starts_on->toDateString()])->count() : 0;

            return [$l->refresh(), $clashes];
        });
    }

    public function cancelLeave(string $leaveId, string $membershipId): LeaveRequest
    {
        return DB::transaction(function () use ($leaveId, $membershipId) {
            $l = LeaveRequest::query()->where('membership_id', $membershipId)->whereKey($leaveId)->lockForUpdate()->firstOrFail();
            if (! in_array($l->status, ['requested', 'approved'], true) || $l->starts_on->isPast() && $l->status === 'approved') {
                throw new OperationsException('leave_not_cancellable', 'This leave can no longer be cancelled.', 409);
            }
            $l->status = 'cancelled';
            $l->save();

            return $l->refresh();
        });
    }

    /** Clock in/out must alternate; a forgotten clock-out never blocks tomorrow (an "in" older than 24h is treated as closed). */
    public function clock(string $membershipId, string $facilityId, string $event): array
    {
        return DB::transaction(function () use ($membershipId, $facilityId, $event) {
            $m = $this->lockPerson($membershipId);
            if (! $m->canAccessFacility($facilityId)) {
                throw new OperationsException('invalid_facility', 'You do not work at this facility.', 422);
            }
            $last = DB::table('attendance_events')->where('organization_id', $this->tenant->requireId())->where('membership_id', $membershipId)->orderByDesc('id')->first();
            $open = $last && $last->event === 'in' && \Carbon\Carbon::parse($last->occurred_at)->gt(now()->subDay());
            if ($event === 'in' && $open) {
                throw new OperationsException('already_clocked_in', 'You are already clocked in.', 409);
            }
            if ($event === 'out' && ! $open) {
                throw new OperationsException('not_clocked_in', 'You are not clocked in.', 409);
            }
            DB::table('attendance_events')->insert(['organization_id' => $this->tenant->requireId(), 'facility_id' => $facilityId, 'membership_id' => $membershipId, 'event' => $event, 'occurred_at' => now()]);

            return ['event' => $event, 'at' => now()->toIso8601String()];
        });
    }
}
