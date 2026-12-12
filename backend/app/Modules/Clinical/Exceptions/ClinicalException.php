<?php

namespace App\Modules\Clinical\Exceptions;

use RuntimeException;

/** Clinical business-rule failure carrying an API error code, HTTP status and optional details. */
class ClinicalException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function encounterClosed(): self
    {
        return new self('encounter_closed', 'This encounter is closed. Use an amendment to correct signed documentation.', 409);
    }
}
