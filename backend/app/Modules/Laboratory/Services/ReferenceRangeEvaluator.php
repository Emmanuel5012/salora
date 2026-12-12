<?php

namespace App\Modules\Laboratory\Services;

use App\Modules\Laboratory\Models\LabReferenceRange;
use App\Modules\Laboratory\Models\LabTestParameter;

/**
 * Flags a numeric result against the reference ranges THE LABORATORY configured for that parameter
 * (sex- and age-specific). The system never supplies clinical ranges of its own: with no configured
 * range a result is 'unflagged', which is different from 'normal'.
 */
class ReferenceRangeEvaluator
{
    /** @return array{flag: string, reference_text: string|null} */
    public function evaluate(LabTestParameter $parameter, float $value, string $sex, int $ageDays): array
    {
        $range = LabReferenceRange::query()->where('parameter_id', $parameter->id)
            ->whereIn('sex', ['any', $sex])->where('age_min_days', '<=', $ageDays)->where('age_max_days', '>=', $ageDays)
            ->get()->sortBy(fn ($r) => $r->sex === 'any' ? 1 : 0)->first();   // a sex-specific range beats a generic one

        if (! $range) {
            return ['flag' => 'unflagged', 'reference_text' => null];
        }

        $flag = 'normal';
        if ($range->critical_low !== null && $value <= $range->critical_low) {
            $flag = 'critical_low';
        } elseif ($range->critical_high !== null && $value >= $range->critical_high) {
            $flag = 'critical_high';
        } elseif ($range->low !== null && $value < $range->low) {
            $flag = 'low';
        } elseif ($range->high !== null && $value > $range->high) {
            $flag = 'high';
        }

        return ['flag' => $flag, 'reference_text' => $range->text_range ?? $this->describe($range, $parameter->unit)];
    }

    private function describe(LabReferenceRange $r, ?string $unit): string
    {
        $unit = $unit ? " {$unit}" : '';
        if ($r->low !== null && $r->high !== null) {
            return rtrim(rtrim(number_format($r->low, 4, '.', ''), '0'), '.').' - '.rtrim(rtrim(number_format($r->high, 4, '.', ''), '0'), '.').$unit;
        }

        return $r->low !== null ? '>= '.(float) $r->low.$unit : ($r->high !== null ? '<= '.(float) $r->high.$unit : '');
    }
}
