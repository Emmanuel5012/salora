<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\IntegrationException;

/** The events the hub sends to a hospital (INTEGRATION_API.md section 6): type, supported schema versions, and the keys `data` must carry. */
class EventTypes
{
    private const TYPES = [
        'booking.requested' => ['versions' => [1], 'required' => ['booking_id', 'reference']],
        'booking.cancelled_by_visitor' => ['versions' => [1], 'required' => ['booking_id', 'reference', 'occurred_at']],
        'booking.expired' => ['versions' => [1], 'required' => ['booking_id', 'reference']],
        'profile.review_decided' => ['versions' => [1], 'required' => ['external_id', 'status']],
        'connection.credential_expiring' => ['versions' => [1], 'required' => ['key_id', 'expires_at']],
        'connection.suspended' => ['versions' => [1], 'required' => ['reason']],
        'connection.reinstated' => ['versions' => [1], 'required' => []],
        'platform.notice' => ['versions' => [1], 'required' => ['message', 'severity']],
    ];

    /** @return array<int, string> */
    public static function names(): array
    {
        return array_keys(self::TYPES);
    }

    public static function validate(string $type, int $version, array $data): void
    {
        $def = self::TYPES[$type] ?? null;
        if (! $def || ! in_array($version, $def['versions'], true)) {
            throw new IntegrationException('unsupported_schema_version', "Event type {$type} version {$version} is not supported.", 422);
        }
        $missing = array_values(array_filter($def['required'], fn ($k) => ! array_key_exists($k, $data)));
        if ($missing) {
            throw new IntegrationException('validation_failed', "Event {$type} is missing required data.", 422, ['missing' => $missing]);
        }
    }
}
