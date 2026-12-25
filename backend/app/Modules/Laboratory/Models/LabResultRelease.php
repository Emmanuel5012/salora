<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

/** One verified test shown to the patient by a clinician's decision. Tied to the verification it was based on. */
class LabResultRelease extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['request_item_id', 'verification_id', 'message', 'released_by', 'released_at'];

    protected function casts(): array
    {
        return ['message' => 'encrypted', 'released_at' => 'datetime'];
    }
}
