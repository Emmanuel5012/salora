<?php

namespace App\Modules\Finance\Contracts;

final class GatewayEvent
{
    public function __construct(
        public readonly string $eventId,
        public readonly string $reference,
        public readonly string $status,            // success|failed
        public readonly int $amountMinor,
        public readonly string $currency,
    ) {}
}
