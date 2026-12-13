<?php

namespace App\Modules\Pharmacy\Services;

use App\Modules\Pharmacy\Models\MedicationInteraction;

/**
 * Looks up drug-drug interactions in the table the ORGANIZATION loaded. No interaction knowledge ships with the
 * software (it is licensed clinical content), so with an empty table nothing is ever flagged: an empty result
 * means "no configured rule matched", never "no interaction exists".
 */
class InteractionChecker
{
    /**
     * @param  array<string, array<int, string>>  $drugs  drug label => ingredient names
     * @return array<int, array{severity: string, description: string, drugs: array<int,string>, ingredients: array<int,string>, source: ?string}>
     */
    public function check(array $drugs): array
    {
        $flat = [];
        foreach ($drugs as $label => $ingredients) {
            foreach ($ingredients as $name) {
                $flat[] = [$label, mb_strtolower(trim($name))];
            }
        }
        $names = array_values(array_unique(array_column($flat, 1)));
        if (count($names) < 2) {
            return [];
        }
        $rules = MedicationInteraction::query()->where('is_active', true)->whereIn('ingredient_a', $names)->whereIn('ingredient_b', $names)->get();

        $found = [];
        foreach ($rules as $rule) {
            foreach ($flat as [$labelA, $ingA]) {
                foreach ($flat as [$labelB, $ingB]) {
                    if ($labelA !== $labelB && $ingA === $rule->ingredient_a && $ingB === $rule->ingredient_b) {
                        $key = $rule->id.'|'.min($labelA, $labelB).'|'.max($labelA, $labelB);
                        $found[$key] = ['severity' => $rule->severity, 'description' => $rule->description, 'drugs' => [$labelA, $labelB],
                            'ingredients' => [$rule->ingredient_a, $rule->ingredient_b], 'source' => $rule->source];
                    }
                }
            }
        }

        return array_values($found);
    }

    /** Store a pair alphabetically so (a,b) and (b,a) are the same rule. @return array{0:string,1:string} */
    public static function pair(string $a, string $b): array
    {
        $x = [mb_strtolower(trim($a)), mb_strtolower(trim($b))];
        sort($x);

        return $x;
    }
}
