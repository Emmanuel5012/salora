<?php

namespace App\Modules\Laboratory\Exceptions;

use RuntimeException;

class LabException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
