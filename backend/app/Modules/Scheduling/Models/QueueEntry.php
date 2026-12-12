<?php

namespace App\Modules\Scheduling\Models;

use App\Support\Tenancy\TenantRecord;

class QueueEntry extends TenantRecord
{
    protected $fillable = ['queue_id','patient_id','appointment_id','queue_date','ticket_number','priority','status','joined_at','called_at','started_at','completed_at'];

    protected function casts(): array
    {
        return ['queue_date' => 'date:Y-m-d', 'joined_at' => 'datetime', 'called_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
