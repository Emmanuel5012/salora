<?php

namespace App\Modules\Scheduling\Models;

use App\Support\Tenancy\TenantRecord;

class WaitlistEntry extends TenantRecord
{
    protected $fillable = ['facility_id','patient_id','provider_membership_id','earliest_at','latest_at','status','offered_slot_id','offered_at','created_by'];

    protected $table = 'appointment_waitlist';

    protected function casts(): array
    {
        return ['earliest_at' => 'datetime', 'latest_at' => 'datetime', 'offered_at' => 'datetime'];
    }
}
