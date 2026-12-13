<?php

namespace App\Http\Middleware;

use App\Modules\Sync\Models\SyncDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For device-side sync routes (token ability "sync"). The token must belong to an APPROVED device of the current organization;
 * a revoked device (whose token was deleted anyway) is told to wipe itself. Records contact time and whether the device has been
 * out of touch for longer than the allowed offline period.
 */
class EnsureSyncDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        $device = $token && isset($token->id) ? SyncDevice::query()->where('token_id', $token->id)->first() : null;

        if (! $device || $device->user_id !== $request->user()->id) {
            return response()->json(['error' => ['code' => 'device_unknown', 'message' => 'This token is not bound to an enrolled device.']], 403);
        }
        if ($device->status !== 'approved') {
            $token->delete();                           // after telling it once; a later 401 must also be treated as "wipe" by the client
            return response()->json(['error' => ['code' => 'device_revoked', 'message' => 'This device is no longer enrolled. Wipe local data.', 'details' => ['wipe' => true]]], 403);
        }
        $max = (int) config('salora.sync.max_offline_hours', 72);
        $stale = $device->last_seen_at !== null && $device->last_seen_at->lt(now()->subHours($max));
        // A device that was out of touch too long stays "stale" until it COMPLETES a fresh snapshot (the controller clears it on the last page).
        if (! $stale) {
            $device->forceFill(['last_seen_at' => now()])->save();
        }

        $request->attributes->set('sync_device', $device);
        $request->attributes->set('sync_stale', $stale);

        return $next($request);
    }
}
