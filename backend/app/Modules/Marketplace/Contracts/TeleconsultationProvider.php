<?php

namespace App\Modules\Marketplace\Contracts;

/**
 * Port for video/voice consultations. NOTHING implements it: a telemedicine provider (video infrastructure, consent
 * capture, recording policy, clinical governance for remote care) is a vendor and policy decision for the organization.
 * Not wired to any route.
 */
interface TeleconsultationProvider
{
    /** @return array{join_url: string, expires_at: string} a one-time room for one appointment */
    public function createRoom(string $appointmentReference, string $startsAtIso8601, int $durationMinutes): array;

    public function closeRoom(string $roomReference): void;
}
