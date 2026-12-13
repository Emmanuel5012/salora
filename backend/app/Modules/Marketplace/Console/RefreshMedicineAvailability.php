<?php

namespace App\Modules\Marketplace\Console;

use App\Modules\Marketplace\Services\MedicineAvailabilityService;
use Illuminate\Console\Command;

class RefreshMedicineAvailability extends Command
{
    protected $signature = 'marketplace:refresh-availability';

    protected $description = 'Copy coarse medicine stock status into the public marketplace tables.';

    public function handle(MedicineAvailabilityService $availability): int
    {
        $this->info('Refreshed '.$availability->refreshAll().' listed medicines.');

        return self::SUCCESS;
    }
}
