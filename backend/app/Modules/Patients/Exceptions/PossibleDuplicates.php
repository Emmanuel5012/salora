<?php

namespace App\Modules\Patients\Exceptions;

use Illuminate\Support\Collection;
use RuntimeException;

class PossibleDuplicates extends RuntimeException
{
    /** @param Collection<int, array{patient: \App\Modules\Patients\Models\Patient, score: int, reasons: array<int,string>}> $candidates */
    public function __construct(public readonly Collection $candidates, public readonly bool $blocking)
    {
        parent::__construct('Possible duplicate patient.');
    }
}
