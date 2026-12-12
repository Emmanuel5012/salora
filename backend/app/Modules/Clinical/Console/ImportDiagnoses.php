<?php

namespace App\Modules\Clinical\Console;

use App\Modules\Clinical\Models\DiagnosisCatalogue;
use Illuminate\Console\Command;

class ImportDiagnoses extends Command
{
    protected $signature = 'salora:import-diagnoses {file : CSV with columns code,title} {--system=icd10 : icd10 or icd11} {--source=who_import}';

    protected $description = 'Import a diagnosis classification (e.g. the official WHO ICD-10/ICD-11 release) into the catalogue';

    public function handle(): int
    {
        $file = $this->argument('file');
        $system = $this->option('system');
        if (! in_array($system, ['icd10', 'icd11'], true) || ! is_readable($file)) {
            $this->error('Unknown system or unreadable file.');

            return self::FAILURE;
        }

        $handle = fopen($file, 'r');
        $header = array_map(fn ($h) => strtolower(trim($h)), fgetcsv($handle) ?: []);
        if (! in_array('code', $header, true) || ! in_array('title', $header, true)) {
            $this->error('The CSV needs "code" and "title" columns.');

            return self::FAILURE;
        }

        $count = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $r = array_combine($header, array_pad($row, count($header), null));
            if (empty($r['code']) || empty($r['title'])) {
                continue;
            }
            DiagnosisCatalogue::query()->updateOrCreate(['system' => $system, 'code' => trim($r['code'])],
                ['title' => trim($r['title']), 'source' => $this->option('source'), 'is_active' => true]);
            $count++;
        }
        fclose($handle);
        $this->info("Imported {$count} {$system} codes.");

        return self::SUCCESS;
    }
}
