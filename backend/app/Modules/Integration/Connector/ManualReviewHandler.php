<?php

namespace App\Modules\Integration\Connector;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The default: every request is stored in the hospital's own inbox for a person to answer (`connector:decide`, and later a staff screen). Nothing
 * is ever accepted automatically, because only the hospital's scheduler and its staff know whether a time is really available.
 */
class ManualReviewHandler implements BookingHandler
{
    public function onBookingRequested(array $request): ?array
    {
        $exists = DB::table('connector_booking_inbox')->where('booking_id', $request['booking_id'])->exists();
        if (! $exists) {
            DB::table('connector_booking_inbox')->insert(['id' => (string) Str::ulid(), 'booking_id' => $request['booking_id'], 'reference' => $request['reference'],
                'payload' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($request)), 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        }

        return null;
    }

    public function onBookingCancelled(array $data): void
    {
        DB::table('connector_booking_inbox')->where('booking_id', $data['booking_id'])->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    public function onBookingExpired(array $data): void
    {
        DB::table('connector_booking_inbox')->where('booking_id', $data['booking_id'])->update(['status' => 'expired', 'updated_at' => now()]);
    }
}
