<?php

namespace App\Modules\Integration\Connector;

use RuntimeException;

/** A failure talking to the central platform: the stable error code from the contract (or a transport code) and the HTTP status if there was one. */
class ConnectorException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly ?int $status = null, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    /** True for failures that may pass by themselves (network, 5xx, rate limit); false for ones a retry cannot fix (403, 404, 409, 422). */
    public function isTransient(): bool
    {
        return $this->status === null || $this->status >= 500 || $this->status === 429 || $this->errorCode === 'unreachable';
    }
}
