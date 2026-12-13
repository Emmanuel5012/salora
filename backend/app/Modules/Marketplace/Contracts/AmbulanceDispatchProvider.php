<?php

namespace App\Modules\Marketplace\Contracts;

/**
 * Port for requesting an ambulance. NOTHING implements it, and the marketplace deliberately offers no "request an
 * ambulance" button: dispatch depends on a licensed operator, maps/geolocation, response-time commitments and a
 * liability model that only the organization and the operator can agree. In an emergency people must call the
 * facility or the national emergency number; the public form says so.
 */
interface AmbulanceDispatchProvider
{
    /** @return array{reference: string, eta_minutes: ?int} */
    public function request(float $latitude, float $longitude, string $contactPhone, string $facilityReference): array;

    public function status(string $reference): string;
}
