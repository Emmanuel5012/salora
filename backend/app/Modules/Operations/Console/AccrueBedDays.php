<?php

namespace App\Modules\Operations\Console;

use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Services\BedDayService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

class AccrueBedDays extends Command
{
    protected $signature = 'admissions:accrue-bed-days';

    protected $description = 'Record today\'s bed-day charge for every patient currently admitted.';

    public function handle(BedDayService $beds, TenantContext $tenant): int
    {
        $total = 0;
        Admission::withoutGlobalScopes()->where('status', 'admitted')->get()->groupBy('organization_id')->each(function ($rows, $orgId) use ($beds, $tenant, &$total) {
            foreach ($rows as $a) {
                try {
                    $total += $tenant->runAs($orgId, fn () => $beds->accrue($a));
                } catch (\Throwable $e) {
                    report($e);                                      // one bad admission must not stop the rest
                }
            }
        });
        $this->info("Accrued {$total} bed-day charges.");

        return self::SUCCESS;
    }
}
