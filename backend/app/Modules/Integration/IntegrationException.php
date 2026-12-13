<?php

namespace App\Modules\Integration;

use RuntimeException;

/** A failure in the integration contract, rendered in the usual envelope with one of the stable error codes (INTEGRATION_API.md section 8). */
class IntegrationException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [], public readonly array $headers = [])
    {
        parent::__construct($message);
    }
}
