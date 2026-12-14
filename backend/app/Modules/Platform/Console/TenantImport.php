<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Portability\TenantImporter;
use Illuminate\Console\Command;

class TenantImport extends Command
{
    protected $signature = 'tenant:import {directory : an export made by tenant:export} {--plan= : package to give the organization here (default: the one it had)} {--allow-different-key : load even though APP_KEY differs (encrypted fields will be unreadable)} {--dry-run : check the export and stop}';

    protected $description = 'Load an export into this (empty) deployment. Verifies before and after; never merges into an existing organization.';

    public function handle(TenantImporter $importer): int
    {
        try {
            $r = $importer->import($this->argument('directory'), ['plan' => $this->option('plan'), 'allow_different_key' => (bool) $this->option('allow-different-key'), 'dry_run' => (bool) $this->option('dry-run')]);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($r['dry_run'] ? 'Checked (nothing loaded): ' : 'Loaded: ').array_sum($r['tables']).' rows in '.count($r['tables']).' tables.');
        foreach ($r['warnings'] as $w) {
            $this->warn($w);
        }
        foreach ($r['skipped_roles'] as $s) {
            $this->warn("Role not assigned: {$s}");
        }
        if (! $r['dry_run']) {
            $this->line('Audit chain: '.(($r['audit_chain']['valid'] ?? false) ? 'intact' : 'BROKEN'));
            $this->line('Next: assign a deployment instance, re-register domains and the platform connection, have members set a new password.');
        }

        return ($r['audit_chain']['valid'] ?? true) ? self::SUCCESS : self::FAILURE;
    }
}
