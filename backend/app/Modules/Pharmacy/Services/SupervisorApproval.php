<?php

namespace App\Modules\Pharmacy\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Pharmacy\Exceptions\PharmacyException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A second person's approval for something that needs one (a large discount, a void when the hospital requires it). The approver proves they are present by typing their
 * own password: an active, different member of pharmacy staff at the facility. Wrong attempts are throttled per approver so a stolen session cannot guess a colleague's password.
 */
class SupervisorApproval
{
    /** @return int the approving user's id */
    public function confirm(?string $membershipId, ?string $password, string $facilityId, User $actor, string $what): int
    {
        if (! $membershipId || ! $password) {
            throw new PharmacyException('supervisor_required', "{$what} needs a supervisor: a second member of pharmacy staff who confirms with their own password.", 422);
        }
        $m = OrganizationMembership::query()->with('user')->find($membershipId);
        if (! $m || $m->status !== 'active' || ! $m->canAccessFacility($facilityId) || ! $m->user->can('pharmacy.manage') || $m->user_id === $actor->id) {
            throw new PharmacyException('invalid_supervisor', 'The supervisor must be a different, active pharmacy staff member at this facility.', 422);
        }
        $key = 'supervisor:'.$m->user_id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new PharmacyException('supervisor_locked', 'Too many failed confirmations. Try again later.', 429);
        }
        if (! Hash::check($password, $m->user->password)) {
            RateLimiter::hit($key, 300);
            throw new PharmacyException('invalid_supervisor', 'The supervisor could not be confirmed.', 422);
        }
        RateLimiter::clear($key);

        return $m->user_id;
    }
}
