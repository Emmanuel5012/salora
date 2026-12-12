<?php

namespace Database\Seeders;

use App\Modules\Clinical\Models\DiagnosisCatalogue;
use Illuminate\Database\Seeder;

/**
 * A SMALL starter sample of common ICD-10 codes so the diagnosis picker works in development.
 * It is NOT the full classification. Load the official WHO release with
 * `php artisan salora:import-diagnoses <file.csv>` before real use.
 */
class DiagnosisSeeder extends Seeder
{
    public const SAMPLE = [
        'A09' => 'Other gastroenteritis and colitis of infectious and unspecified origin', 'A01.0' => 'Typhoid fever',
        'B50.9' => 'Plasmodium falciparum malaria, unspecified', 'B54' => 'Unspecified malaria', 'B20' => 'Human immunodeficiency virus [HIV] disease',
        'A15.0' => 'Tuberculosis of lung', 'E11.9' => 'Type 2 diabetes mellitus without complications', 'E10.9' => 'Type 1 diabetes mellitus without complications',
        'E66.9' => 'Obesity, unspecified', 'D64.9' => 'Anaemia, unspecified', 'D57.1' => 'Sickle-cell disease without crisis',
        'I10' => 'Essential (primary) hypertension', 'I50.9' => 'Heart failure, unspecified', 'I63.9' => 'Cerebral infarction, unspecified',
        'J06.9' => 'Acute upper respiratory infection, unspecified', 'J18.9' => 'Pneumonia, unspecified', 'J45.9' => 'Asthma, unspecified',
        'K29.7' => 'Gastritis, unspecified', 'K35.8' => 'Acute appendicitis, other and unspecified', 'N39.0' => 'Urinary tract infection, site not specified',
        'O14.9' => 'Pre-eclampsia, unspecified', 'O80' => 'Single spontaneous delivery', 'P07.3' => 'Other preterm infants',
        'R50.9' => 'Fever, unspecified', 'R51' => 'Headache', 'R07.4' => 'Chest pain, unspecified', 'R10.4' => 'Other and unspecified abdominal pain',
        'M54.5' => 'Low back pain', 'L30.9' => 'Dermatitis, unspecified', 'S06.0' => 'Concussion', 'T14.9' => 'Injury, unspecified',
        'Z00.0' => 'General medical examination', 'Z34.9' => 'Supervision of normal pregnancy, unspecified', 'Z23' => 'Need for immunization against single bacterial diseases',
        'F32.9' => 'Depressive episode, unspecified', 'F41.9' => 'Anxiety disorder, unspecified', 'G40.9' => 'Epilepsy, unspecified', 'H10.9' => 'Conjunctivitis, unspecified',
    ];

    public function run(): void
    {
        foreach (self::SAMPLE as $code => $title) {
            DiagnosisCatalogue::query()->updateOrCreate(['system' => 'icd10', 'code' => $code], ['title' => $title, 'source' => 'starter_sample', 'is_active' => true]);
        }
    }
}
