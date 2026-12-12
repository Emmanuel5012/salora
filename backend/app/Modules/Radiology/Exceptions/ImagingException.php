<?php

namespace App\Modules\Radiology\Exceptions;

use RuntimeException;

class ImagingException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
