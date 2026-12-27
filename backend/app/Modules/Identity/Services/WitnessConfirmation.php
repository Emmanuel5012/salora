<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A second person who is PRESENT, for example when a controlled medicine is supplied or given: the witness proves it by typing their own password
 * (a colleague's membership id alone would let someone "witness" themselves). Wrong attempts are throttled per witness, whatever they are asked to
 * witness, so a stolen session cannot be used to guess a colleague's password.
 */
class WitnessConfirmation
{
    /**
     * @return array{0: ?User, 1: ?string} the person, and what is wrong: null when they confirmed, 'invalid' when they may not witness this, 'locked' after too
     *                                     many wrong passwords, 'failed' when the password was not theirs. The caller says it in its own words and audits it.
     */
    public function confirm(string $membershipId, ?string $password, string $facilityId, string $permission, User $actor): array
    {
        $m = OrganizationMembership::query()->with('user')->find($membershipId);
        if (! $m || $m->status !== 'active' || $m->user?->status !== 'active' || ! $m->canAccessFacility($facilityId) || ! $m->user->can($permission) || $m->user_id === $actor->id) {
            return [null, 'invalid'];
        }
        $key = 'witness:'.$m->user_id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return [$m->user, 'locked'];
        }
        if (! $password || ! Hash::check($password, $m->user->password)) {
            RateLimiter::hit($key, 300);

            return [$m->user, 'failed'];
        }
        RateLimiter::clear($key);

        return [$m->user, null];
    }

    /** Who else could witness here. Names only: people who record medicines may not read the user list. */
    public function candidates(string $facilityId, string $permission, User $actor): array
    {
        return OrganizationMembership::query()->with('user')->where('status', 'active')->where('user_id', '<>', $actor->id)->get()
            ->filter(fn ($m) => $m->user && $m->user->status === 'active' && $m->canAccessFacility($facilityId) && $m->user->can($permission))
            ->map(fn ($m) => ['membership_id' => $m->id, 'name' => $m->user->name])->sortBy('name')->values()->all();
    }
}
