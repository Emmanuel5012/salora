<?php

namespace App\Modules\PatientPortal\Console;

use App\Modules\PatientPortal\Services\SlotBookingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireBookings extends Command
{
    protected $signature = 'patient-bookings:expire';

    protected $description = 'Give back times that were not paid for, and close bookings nobody answered before the time came.';

    public function handle(SlotBookingService $bookings): int
    {
        $this->info('Bookings closed: '.$bookings->expire());
        DB::table('patient_connect_codes')->whereIn('id', DB::table('patient_connect_codes')->where('expires_at', '<', now()->subHour())->limit(500)->pluck('id'))->delete();

        return self::SUCCESS;
    }
}
