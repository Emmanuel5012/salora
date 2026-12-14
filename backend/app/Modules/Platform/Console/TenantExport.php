<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Portability\ArchiveCrypto;
use App\Modules\Platform\Portability\TenantExporter;
use Illuminate\Console\Command;

class TenantExport extends Command
{
    protected $signature = 'tenant:export {organization : organization id} {directory : an empty directory to write into} {--encrypt : encrypt the finished export with a passphrase (from the environment variable named by --passphrase-env, or asked for)} {--passphrase-env=TENANT_EXPORT_PASSPHRASE : name of the environment variable holding the passphrase}';

    protected $description = 'Export one organization to a directory (data, attachments, manifest with checksums). Read-only.';

    public function handle(TenantExporter $exporter): int
    {
        $passphrase = null;
        if ($this->option('encrypt')) {
            $passphrase = getenv((string) $this->option('passphrase-env')) ?: null;
            if ($passphrase === null) {
                $passphrase = (string) $this->secret('Passphrase for the export (at least 16 characters)');
                if ($passphrase !== (string) $this->secret('Type it again')) {
                    $this->error('The two passphrases differ.');

                    return self::FAILURE;
                }
            }
            try {
                ArchiveCrypto::requireStrong($passphrase);
            } catch (\Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        try {
            $m = $exporter->export($this->argument('organization'), $this->argument('directory'));
            if ($passphrase !== null) {
                ArchiveCrypto::encryptDirectory($this->argument('directory'), $passphrase);
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Exported %s: %d tables, %d rows, %d attachments.', $m['organization']['name'], count($m['tables']), array_sum(array_column($m['tables'], 'rows')), count($m['files'])));
        foreach ($m['missing_files'] as $f) {
            $this->warn("Attachment missing on the source: {$f['path']}");
        }
        $this->line($passphrase !== null ? 'The export is encrypted with your passphrase. Keep the passphrase apart from the files (it is not stored and cannot be recovered), and keep the same APP_KEY on the target.'
            : 'The directory is NOT encrypted and holds patient data: protect it like the database (or export again with --encrypt), and keep the same APP_KEY on the target.');

        return $m['missing_files'] ? 2 : self::SUCCESS;
    }
}
