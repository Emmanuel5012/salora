<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class WardRound extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','ward_id','started_by','started_at','ended_by','ended_at','summary','patients_on_ward','patients_seen','open_key'];

    protected function casts(): array
    {
        return ['summary' => 'encrypted', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','ward_id','started_by','started_at','ended_by','ended_at','patients_on_ward','patients_seen'];
    }
}
