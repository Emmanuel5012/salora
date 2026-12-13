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
            $l = new LeaveRequest(['membership_id' => $membershipId, 'type' => $d['type'], 'starts_on' => $d['starts_on'], 'ends_on' => $d['ends_on'], 'reason' => $d['reason'] ?? null]);
            $l->status = 'requested';
            $l->save();

            return $l->refresh();
        });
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
