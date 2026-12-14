<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class WardHandover extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','ward_id','shift','handed_over_by','handed_over_at','summary','patients_on_ward','acknowledged_by','acknowledged_at'];

    protected function casts(): array
    {
        return ['summary' => 'encrypted', 'handed_over_at' => 'datetime', 'acknowledged_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','ward_id','shift','handed_over_by','handed_over_at','patients_on_ward','acknowledged_by','acknowledged_at'];
    }
}
