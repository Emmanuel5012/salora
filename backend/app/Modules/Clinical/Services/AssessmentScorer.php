<?php

namespace App\Modules\Clinical\Services;

use App\Modules\Clinical\Exceptions\ClinicalException;

/**
 * Scores the standard bedside tools from the individual answers (so the score can always be re-checked): Braden (pressure-injury risk), Morse (falls risk),
 * Glasgow Coma Scale and a 0-10 pain rating. The bands are the published ones for each tool; they describe a score, they do not decide care, and a hospital's own
 * protocol takes precedence. Every answer must be present and within the tool's allowed values.
 */
class AssessmentScorer
{
    /** tool => item => allowed values */
    private const TOOLS = [
        'braden' => ['sensory_perception' => [1, 2, 3, 4], 'moisture' => [1, 2, 3, 4], 'activity' => [1, 2, 3, 4], 'mobility' => [1, 2, 3, 4], 'nutrition' => [1, 2, 3, 4], 'friction_shear' => [1, 2, 3]],
        'morse' => ['history_of_falling' => [0, 25], 'secondary_diagnosis' => [0, 15], 'ambulatory_aid' => [0, 15, 30], 'iv_therapy' => [0, 20], 'gait' => [0, 10, 20], 'mental_status' => [0, 15]],
        'gcs' => ['eye' => [1, 2, 3, 4], 'verbal' => [1, 2, 3, 4, 5], 'motor' => [1, 2, 3, 4, 5, 6]],
        'pain' => ['rating' => [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]],
    ];

    public const TOOL_NAMES = ['braden', 'morse', 'gcs', 'pain'];

    /** @return array{score: int, band: string, items: array<string,int>} */
    public function score(string $tool, array $items): array
    {
        $spec = self::TOOLS[$tool] ?? throw new ClinicalException('unknown_tool', 'Unknown assessment tool.', 422);
        $clean = [];
        foreach ($spec as $name => $allowed) {
            $v = $items[$name] ?? null;
            if (! (is_int($v) || (is_string($v) && ctype_digit($v))) || ! in_array((int) $v, $allowed, true)) {
                throw new ClinicalException('invalid_item', "'{$name}' must be one of: ".implode(', ', $allowed).'.', 422, ['item' => $name, 'allowed' => $allowed]);
            }
            $clean[$name] = (int) $items[$name];
        }
        if ($extra = array_diff(array_keys($items), array_keys($spec))) {
            throw new ClinicalException('unknown_item', 'Unknown item: '.implode(', ', $extra).'.', 422);
        }
        $score = array_sum($clean);

        return ['score' => $score, 'band' => $this->band($tool, $score), 'items' => $clean];
    }

    private function band(string $tool, int $s): string
    {
        return match ($tool) {
            'braden' => $s <= 9 ? 'very high risk' : ($s <= 12 ? 'high risk' : ($s <= 14 ? 'moderate risk' : ($s <= 18 ? 'mild risk' : 'no risk'))),
            'morse' => $s <= 24 ? 'no risk' : ($s <= 44 ? 'low risk' : 'high risk'),
            'gcs' => $s >= 13 ? 'mild' : ($s >= 9 ? 'moderate' : 'severe'),
            'pain' => $s === 0 ? 'no pain' : ($s <= 3 ? 'mild' : ($s <= 6 ? 'moderate' : 'severe')),
        };
    }
}
