<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Portability\TenantExporter;
use Illuminate\Console\Command;

class TenantExport extends Command
{
    protected $signature = 'tenant:export {organization : organization id} {directory : an empty directory to write into}';

    protected $description = 'Export one organization to a directory (data, attachments, manifest with checksums). Read-only.';

    public function handle(TenantExporter $exporter): int
    {
        try {
            $m = $exporter->export($this->argument('organization'), $this->argument('directory'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Exported %s: %d tables, %d rows, %d attachments.', $m['organization']['name'], count($m['tables']), array_sum(array_column($m['tables'], 'rows')), count($m['files'])));
        foreach ($m['missing_files'] as $f) {
            $this->warn("Attachment missing on the source: {$f['path']}");
        }
        $this->line('The directory is NOT encrypted and holds patient data: protect it like the database, and keep the same APP_KEY on the target.');

        return $m['missing_files'] ? 2 : self::SUCCESS;
    }
}
