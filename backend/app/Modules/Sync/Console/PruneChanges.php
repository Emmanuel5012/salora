<?php

namespace App\Modules\Sync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneChanges extends Command
{
    protected $signature = 'sync:prune';

    protected $description = 'Delete change-feed rows older than the retention period (devices behind them must re-sync).';

    public function handle(): int
    {
        $days = max((int) config('salora.sync.retain_days', 5), (int) ceil(config('salora.sync.max_offline_hours', 72) / 24) + 1);   // never shorter than the offline allowance
        $cutoff = now()->subDays($days);
        $total = 0;
        DB::table('sync_changes')->where('created_at', '<', $cutoff)->select('organization_id')->distinct()->pluck('organization_id')->each(function ($org) use ($cutoff, &$total) {
            $max = (int) DB::table('sync_changes')->where('organization_id', $org)->where('created_at', '<', $cutoff)->max('id');
            DB::transaction(function () use ($org, $max, &$total) {
                $total += DB::table('sync_changes')->where('organization_id', $org)->where('id', '<=', $max)->delete();
                $current = (int) DB::table('sync_state')->where('organization_id', $org)->value('pruned_up_to');
                DB::table('sync_state')->updateOrInsert(['organization_id' => $org], ['pruned_up_to' => max($current, $max)]);
            });
        });
        $this->info("Pruned {$total} change(s).");

        return self::SUCCESS;
    }
}
