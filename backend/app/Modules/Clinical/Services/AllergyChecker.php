<?php

namespace App\Modules\Clinical\Services;

use App\Modules\Patients\Models\PatientAllergy;

/**
 * Name-based allergy screening. It compares the prescribed medication name against the patient's recorded
 * allergens (either containing the other, words of 4+ letters). It does NOT know drug classes or
 * cross-reactivity (e.g. penicillin vs amoxicillin): that needs the licensed drug database planned for
 * Phase 5. A clear result is therefore "no recorded allergen matches the name", never "safe".
 */
class AllergyChecker
{
    /** @return array<int, array{allergen: string, severity: string, medication: string}> */
    public function conflicts(string $patientId, array $medicationNames): array
    {
        $allergies = PatientAllergy::query()->where('patient_id', $patientId)->where('status', 'active')->get();
        $found = [];
        foreach ($medicationNames as $name) {
            foreach ($allergies as $allergy) {
                if ($this->matches($name, $allergy->allergen)) {
                    $found[] = ['allergen' => $allergy->allergen, 'severity' => $allergy->severity, 'medication' => $name];
                }
            }
        }

        return $found;
    }

    /**
     * Same screening, but per DRUG: each prescribed drug has a label and every name it is known by (typed name, generic,
     * brand, ingredients). A drug/allergen pair is reported once however many of its names match.
     *
     * @param  array<int, array{label: string, names: array<int, ?string>}>  $drugs  one entry PER prescribed item (two items may share a name)
     * @return array<int, array{allergen: string, severity: string, medication: string}>
     */
    public function conflictsForDrugs(string $patientId, array $drugs): array
    {
        $allergies = PatientAllergy::query()->where('patient_id', $patientId)->where('status', 'active')->get();
        $found = [];
        foreach ($drugs as $drug) {
            $label = $drug['label'];
            foreach ($allergies as $allergy) {
                foreach (array_filter(array_merge([(string) $label], $drug['names'])) as $name) {
                    if ($this->matches($name, $allergy->allergen)) {
                        $found[] = ['allergen' => $allergy->allergen, 'severity' => $allergy->severity, 'medication' => (string) $label];
                        break;
                    }
                }
            }
        }

        return $found;
    }

    private function matches(string $medication, string $allergen): bool
    {
        $m = mb_strtolower(trim($medication));
        $a = mb_strtolower(trim($allergen));
        if ($m === '' || $a === '') {
            return false;
        }
        if (str_contains($m, $a) || str_contains($a, $m)) {
            return true;
        }
        foreach (preg_split('/[^a-z0-9]+/i', $a) as $word) {
            if (mb_strlen($word) >= 4 && str_contains($m, $word)) {
                return true;
            }
        }

        return false;
    }
}
