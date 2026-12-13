<?php

namespace App\Modules\Marketplace\Console;

use App\Modules\Marketplace\Services\BookingRequestService;
use Illuminate\Console\Command;

class MaintainBookingRequests extends Command
{
    protected $signature = 'marketplace:maintain-requests';

    protected $description = 'Expire unanswered booking requests and erase personal details of old closed ones (data minimisation).';

    public function handle(BookingRequestService $bookings): int
    {
        $this->info('Expired: '.$bookings->expireStale().'; personal details erased: '.$bookings->purgeOld());

        return self::SUCCESS;
    }
}
