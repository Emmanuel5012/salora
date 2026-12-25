<?php

namespace App\Modules\PatientPortal\Models;

use App\Support\Tenancy\TenantRecord;

/** Money paid online for a booking. Amounts are kobo. */
class BookingPayment extends TenantRecord
{
    protected $fillable = ['booking_request_id', 'gateway', 'reference', 'amount_minor', 'currency', 'checkout_url'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'in_ledger' => 'boolean', 'completed_at' => 'datetime', 'refunded_at' => 'datetime'];
    }
}
