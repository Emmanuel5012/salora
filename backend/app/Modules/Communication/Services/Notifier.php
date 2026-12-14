<?php

namespace App\Modules\Communication\Services;

use App\Modules\Communication\Models\UserNotification;
use App\Modules\Identity\Models\OrganizationMembership;
use Illuminate\Support\Facades\Gate;

/**
 * In-app notifications for staff. They are a nudge to look at a record, never a carrier of clinical detail: the text says what kind of thing happened
 * and where to find it. A failure here must never undo the action that caused it, so callers use `safely`.
 */
class Notifier
{
    public function toUser(int $userId, string $kind, string $title, ?string $body = null, ?string $entityType = null, ?string $entityId = null, ?string $facilityId = null): UserNotification
    {
        return UserNotification::query()->create(['user_id' => $userId, 'facility_id' => $facilityId, 'kind' => $kind, 'title' => $title, 'body' => $body,
            'entity_type' => $entityType, 'entity_id' => $entityId]);
    }

    /**
     * Everyone in the organization who can act at the facility and holds the permission (at most 50, the actor excluded).
     *
     * @return int how many were notified
     */
    public function toPermission(string $permission, string $facilityId, string $kind, string $title, ?string $body = null, ?string $entityType = null, ?string $entityId = null, ?int $exceptUserId = null): int
    {
        $n = 0;
        OrganizationMembership::query()->with('user')->where('status', 'active')->limit(500)->get()->each(function ($m) use ($permission, $facilityId, $kind, $title, $body, $entityType, $entityId, $exceptUserId, &$n) {
            if ($n >= 50 || ! $m->user || $m->user_id === $exceptUserId || ! $m->canAccessFacility($facilityId) || ! $m->user->can($permission)) {
                return;
            }
            $this->toUser($m->user_id, $kind, $title, $body, $entityType, $entityId, $facilityId);
            $n++;
        });

        return $n;
    }

    /** Run a notification step so that its failure is reported but never breaks the caller. */
    public static function safely(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
