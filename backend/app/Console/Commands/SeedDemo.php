<?php

namespace App\Console\Commands;

use App\Modules\Platform\Demo\DemoException;
use App\Modules\Platform\Demo\DemoHospital;
use App\Modules\Platform\Models\Organization;
use Illuminate\Console\Command;

/**
 * Creates ONE clearly labelled demonstration organization for evaluation and training, or with --refresh gives the existing one a new day of work. Everything is
 * fake (invented names, a reserved example domain) and the organization name starts with "DEMO". The password is generated and printed once; nothing is hardcoded.
 * Refuses to run in production unless explicitly allowed. The administration portal's "Load demo data" button does the same through the same service.
 */
class SeedDemo extends Command
{
    protected $signature = 'salora:seed-demo {--allow-production : run even when APP_ENV=production} {--refresh : load what is missing and a new day of work into the demo hospital that is already here} {--new-password : with --refresh, give every demo account a new password and sign everyone out of the demo}';

    protected $description = 'Create a labelled DEMO hospital with staff, patients and a working day in every department, or refresh the one that is here.';

    public function handle(DemoHospital $demo): int
    {
        if (app()->environment('production') && ! $this->option('allow-production')) {
            $this->error('Refusing to create demo data in production. Pass --allow-production if you really mean it (for a separate demo tenant).');

            return self::FAILURE;
        }
        $refresh = (bool) $this->option('refresh');
        if (! $refresh && Organization::query()->where('name', 'like', 'DEMO %')->exists()) {
            $this->error('A demo organization already exists. Use --refresh to load a new day of work into it.');

            return self::FAILURE;
        }
        if ($refresh && ! $demo->find()) {
            $this->error('There is no demo hospital to refresh. Run this without --refresh to create one.');

            return self::FAILURE;
        }

        try {
            $r = $demo->load((bool) $this->option('new-password'));
        } catch (DemoException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->warn('DEMO DATA: invented people, medicines, stock and prices, for evaluation and training only. Never use it for real patients.');
        $this->info("Organization: {$r['organization']->name} (runs until {$r['organization']->demo_expires_at->toDateTimeString()} UTC)");
        $this->line($r['added'] ? 'Added: '.implode(', ', array_map(fn ($n, $what) => "{$n} {$what}", $r['added'], array_keys($r['added']))) : 'Everything for today was already there.');
        foreach ($r['not_loaded'] as $problem) {
            $this->error("Not loaded: {$problem['part']}. {$problem['reason']}");
        }
        $this->line($r['password'] ? 'Password for every demo account (shown once, not stored anywhere): '.$r['password'] : 'The demo accounts keep the password they have.');
        $this->table(['Role', 'Email'], array_map('array_values', $r['accounts']));

        return self::SUCCESS;
    }
}
