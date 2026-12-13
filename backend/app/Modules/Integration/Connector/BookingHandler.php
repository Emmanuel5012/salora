<?php

namespace App\Modules\Integration\Connector;

/**
 * The hospital's side of a booking: this is where the hospital's OWN scheduler is consulted. The connector calls it once per event it has not
 * seen before. Return a decision to have it sent to the hub, or null to leave the request waiting for a person.
 */
interface BookingHandler
{
    /**
     * @param  array<string, mixed>  $request  the `data` of a booking.requested event
     * @return array{decision: string, confirmed_for?: string, proposed_for?: string, hospital_reference?: string, reason_code?: string, public_message?: string}|null
     */
    public function onBookingRequested(array $request): ?array;

    /** @param array<string, mixed> $data */
    public function onBookingCancelled(array $data): void;

    /** @param array<string, mixed> $data */
    public function onBookingExpired(array $data): void;
}
