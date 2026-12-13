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
        $provider = app(\App\Modules\Integration\Services\ProviderBookingService::class);
        $this->info('Expired: '.($bookings->expireStale() + $provider->expireStale()).'; personal details erased: '.($bookings->purgeOld() + $provider->purgeOld()));

        return self::SUCCESS;
    }
}
