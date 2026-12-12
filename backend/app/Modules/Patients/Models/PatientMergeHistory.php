<?php

namespace App\Modules\Patients\Models;

use App\Support\Tenancy\TenantRecord;

class PatientMergeHistory extends TenantRecord
{
    protected $table = 'patient_merge_history';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['moved' => 'array', 'merged_at' => 'datetime'];
    }
}
