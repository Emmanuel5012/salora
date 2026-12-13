<?php

namespace Tests\Support;

use App\Modules\Integration\Connector\BookingHandler;
use Illuminate\Support\Facades\DB;

/**
 * A stand-in for a hospital scheduler, used ONLY by the two-instance harness: it accepts a request for 09:30 on the preferred day, and rejects
 * the "evening" window. (The shipped handler never decides by itself; see ManualReviewHandler.)
 */
class HarnessHandler implements BookingHandler
{
    public function onBookingRequested(array $request): ?array
    {
        DB::table('connector_booking_inbox')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'booking_id' => $request['booking_id'], 'reference' => $request['reference'],
            'payload' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($request)), 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        if ($request['preferred_window'] === 'evening') {
            return ['decision' => 'reject', 'reason_code' => 'no_evening_clinic', 'public_message' => 'We have no evening clinic.'];
        }

        return ['decision' => 'accept', 'confirmed_for' => $request['preferred_date'].'T08:30:00Z', 'hospital_reference' => 'HOSP-'.strtoupper(substr($request['reference'], 3))];
    }

    public function onBookingCancelled(array $data): void
    {
        DB::table('connector_booking_inbox')->where('booking_id', $data['booking_id'])->update(['status' => 'cancelled']);
    }

    public function onBookingExpired(array $data): void
    {
        DB::table('connector_booking_inbox')->where('booking_id', $data['booking_id'])->update(['status' => 'expired']);
    }
}
