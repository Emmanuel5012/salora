<?php

namespace App\Modules\Sync\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Sync\Models\SyncDevice;
use App\Modules\Sync\SyncException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Device lifecycle: request (online, by the user) -> approve (someone else, online) -> token (the requester, once approved) -> revoke.
 * The device token carries ONLY the "sync" ability, so it cannot call the rest of the API, and revoking a device deletes it.
 */
class SyncDeviceService
{
    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    public function request(User $user, string $name, string $platform, array $facilityIds): SyncDevice
    {
        $membership = $this->tenant->membership();
        foreach ($facilityIds as $fid) {
            if (! DB::table('facilities')->where('organization_id', $this->tenant->requireId())->where('id', $fid)->exists() || ! $membership->canAccessFacility($fid)) {
                throw new SyncException('invalid_facility', 'You can only request a device for facilities you work at.', 422);
            }
        }
        $limit = (int) config('salora.sync.max_devices_per_user', 3);
        if (SyncDevice::query()->where('user_id', $user->id)->whereIn('status', ['requested', 'approved'])->count() >= $limit) {
            throw new SyncException('too_many_devices', "You can have at most {$limit} devices. Revoke one first.", 422);
        }
        if (! \Illuminate\Support\Facades\Gate::forUser($user)->allows('patients.view')) {
            throw new SyncException('forbidden', 'Your role cannot hold patient data on a device.', 403);
        }
        $d = new SyncDevice(['user_id' => $user->id, 'name' => $name, 'platform' => $platform, 'facility_ids' => array_values(array_unique($facilityIds))]);
        $d->status = 'requested';
        $d->save();
        $this->audit->record('sync.device.requested', ['entity_type' => 'sync_device', 'entity_id' => $d->id]);

        return $d->refresh();
    }

    public function approve(string $id, User $actor): SyncDevice
    {
        return DB::transaction(function () use ($id, $actor) {
            $d = SyncDevice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($d->status !== 'requested') {
                throw new SyncException('invalid_state', "A {$d->status} device cannot be approved.", 409);
            }
            if ($d->user_id === $actor->id) {
                throw new SyncException('self_approval', 'Someone else must approve your device.', 403);
            }
            $d->status = 'approved';
            $d->approved_by = $actor->id;
            $d->approved_at = now();
            $d->save();
            $this->audit->record('sync.device.approved', ['entity_type' => 'sync_device', 'entity_id' => $d->id]);

            return $d->refresh();
        });
    }

    /** Only the person the device was approved for can collect its token; asking again replaces (and so invalidates) the old one. @return array{0: SyncDevice, 1: string} */
    public function issueToken(string $id, User $user): array
    {
        return DB::transaction(function () use ($id, $user) {
            $d = SyncDevice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($d->user_id !== $user->id) {
                abort(404);
            }
            if ($d->status !== 'approved') {
                throw new SyncException('not_approved', 'This device has not been approved.', 409);
            }
            if ($d->token_id) {
                PersonalAccessToken::query()->whereKey($d->token_id)->delete();
            }
            $token = $user->createToken("sync-device:{$d->id}", ['sync'], now()->addDays((int) config('salora.sync.token_days', 30)));
            $d->token_id = $token->accessToken->id;
            $d->save();
            $this->audit->record('sync.device.token_issued', ['entity_type' => 'sync_device', 'entity_id' => $d->id]);

            return [$d->refresh(), $token->plainTextToken];
        });
    }

    public function revoke(string $id, User $actor, string $reason): SyncDevice
    {
        return DB::transaction(function () use ($id, $actor, $reason) {
            $d = SyncDevice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($d->status === 'revoked') {
                throw new SyncException('invalid_state', 'This device is already revoked.', 409);
            }
            // The token stays (it can only reach the sync middleware, which now refuses it) so the device is told to wipe on its next call; the
            // middleware deletes it after answering once. It carries no other ability, so it opens nothing meanwhile.
            $d->status = 'revoked';
            $d->revoked_by = $actor->id;
            $d->revoked_at = now();
            $d->revoke_reason = $reason;
            $d->save();
            $this->audit->record('sync.device.revoked', ['entity_type' => 'sync_device', 'entity_id' => $d->id, 'justification' => $reason]);

            return $d->refresh();
        });
    }

    /** Facilities this device may still use: what it was approved for, intersected with what the user can access NOW. */
    public function facilitiesFor(SyncDevice $device, OrganizationMembership $membership): array
    {
        return array_values(array_filter($device->facility_ids ?? [], fn ($f) => $membership->canAccessFacility($f)));
    }
}
