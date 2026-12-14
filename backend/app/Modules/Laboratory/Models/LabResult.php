<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabResult extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['request_item_id','parameter_id','patient_id','value','numeric_value','unit','flag','reference_text','supersedes_id','correction_reason','entered_by','entered_at','comment'];

    protected function casts(): array
    {
        return ['value' => 'encrypted','comment' => 'encrypted','numeric_value' => 'float','entered_at' => 'datetime'];
    }
}
