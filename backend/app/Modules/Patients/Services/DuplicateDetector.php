<?php

namespace App\Modules\Patients\Services;

use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientIdentifier;
use App\Support\BlindIndex;
use Illuminate\Support\Collection;

/**
 * Scores likely duplicates inside the current organization (tenant scope applies).
 *   100 same government/insurance identifier   (blocks registration - cannot be overridden)
 *    90 same phone and date of birth           (can be overridden: twins / family phones)
 *    80 same name and date of birth
 *    60 same surname, date of birth, first name within edit distance 2
 */
class DuplicateDetector
{
    public const MIN_SCORE = 60;

    public const BLOCKING_SCORE = 100;

    /**
     * @param  array{first_name:string,last_name:string,date_of_birth:string,phone?:?string,identifiers?:array<int,array{type:string,value:string}>}  $data
     * @return Collection<int, array{patient: Patient, score: int, reasons: array<int,string>}>
     */
    public function find(array $data, ?string $excludePatientId = null): Collection
    {
        $dob = (string) $data['date_of_birth'];
        $first = mb_strtolower(trim($data['first_name']));
        $last = mb_strtolower(trim($data['last_name']));
        $phoneHash = BlindIndex::phone($data['phone'] ?? null);
        $idHashes = collect($data['identifiers'] ?? [])->map(fn ($i) => BlindIndex::make($i['value']))->all();

        $candidates = Patient::query()
            ->where('status', '!=', 'merged')
            ->when($excludePatientId, fn ($q) => $q->where('id', '!=', $excludePatientId))
            ->where(function ($q) use ($idHashes, $phoneHash, $dob, $last) {
                if ($idHashes) {
                    $q->orWhereIn('id', PatientIdentifier::query()->whereIn('value_hash', $idHashes)->select('patient_id'));
                }
                if ($phoneHash) {
                    $q->orWhere(fn ($w) => $w->where('phone_hash', $phoneHash)->where('date_of_birth', $dob));
                }
                $q->orWhere(fn ($w) => $w->where('date_of_birth', $dob)->where('search_name', 'like', $last.' %'));
            })
            ->limit(25)->get();

        $matchedByIdentifier = $idHashes
            ? PatientIdentifier::query()->whereIn('value_hash', $idHashes)->pluck('patient_id')->flip()
            : collect();

        return $candidates->map(function (Patient $p) use ($matchedByIdentifier, $phoneHash, $dob, $first, $last) {
            $score = 0;
            $reasons = [];
            if ($matchedByIdentifier->has($p->id)) {
                $score = 100;
                $reasons[] = 'same identifier';
            }
            $sameDob = $p->date_of_birth->format('Y-m-d') === $dob;
            if ($sameDob && $phoneHash && $p->phone_hash === $phoneHash) {
                $score = max($score, 90);
                $reasons[] = 'same phone and date of birth';
            }
            if ($sameDob && mb_strtolower($p->last_name) === $last) {
                $distance = levenshtein(mb_strtolower($p->first_name), $first);
                if ($distance === 0) {
                    $score = max($score, 80);
                    $reasons[] = 'same name and date of birth';
                } elseif ($distance <= 2) {
                    $score = max($score, 60);
                    $reasons[] = 'similar name and same date of birth';
                }
            }

            return ['patient' => $p, 'score' => $score, 'reasons' => $reasons];
        })->filter(fn ($c) => $c['score'] >= self::MIN_SCORE)->sortByDesc('score')->values();
    }
}
