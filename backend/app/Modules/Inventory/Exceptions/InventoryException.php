<?php

namespace App\Modules\Inventory\Exceptions;

use RuntimeException;

class InventoryException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
