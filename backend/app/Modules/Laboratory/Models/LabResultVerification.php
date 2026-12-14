<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabResultVerification extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'lab_result_verifications';

    protected $fillable = ['request_item_id','outcome','verified_by','comment','verified_at','auto','delta_reviewed'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }
}
