<?php

namespace App\Modules\Scheduling\Exceptions;

use RuntimeException;

/** Business-rule failure with an API error code and HTTP status. */
class SchedulingException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public static function slotUnavailable(): self
    {
        return new self('slot_unavailable', 'That time slot is no longer available.', 409);
    }

    public static function invalidTransition(string $from, string $to): self
    {
        return new self('invalid_transition', "An appointment cannot move from '{$from}' to '{$to}'.", 422);
    }
}
