<?php

namespace App\Modules\Sync\Services;

use RuntimeException;

/** Thrown by an adapter when the server's current state means the device's change cannot be applied as sent. */
class MutationConflict extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly array $serverState = [])
    {
        parent::__construct($reason);
    }
}
