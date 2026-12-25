<?php

namespace App\Modules\PatientPortal\Console;

use App\Modules\PatientPortal\Services\BookingPaymentService;
use Illuminate\Console\Command;

class FindLatePayments extends Command
{
    protected $signature = 'patient-bookings:find-late-payments';

    protected $description = 'Ask the payment provider about payment pages left open when a booking ended, so money that arrives late is listed to be returned.';

    public function handle(BookingPaymentService $payments): int
    {
        $this->info('Late payments found: '.$payments->findLatePayments());

        return self::SUCCESS;
    }
}
