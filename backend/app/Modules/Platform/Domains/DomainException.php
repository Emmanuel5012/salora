<?php

namespace App\Modules\Platform\Domains;

use RuntimeException;

/** A refusal from the domain registry, with a stable code and an HTTP status (rendered as the usual error envelope). */
class DomainException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
