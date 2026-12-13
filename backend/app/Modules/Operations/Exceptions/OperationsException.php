<?php

namespace App\Modules\Operations\Exceptions;

use RuntimeException;

class OperationsException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
