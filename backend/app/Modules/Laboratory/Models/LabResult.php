<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabResult extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['request_item_id','parameter_id','patient_id','value','numeric_value','unit','flag','reference_text','supersedes_id','correction_reason','entered_by','entered_at','comment','delta_flag','delta_previous','delta_change_percent'];

    protected function casts(): array
    {
        return ['value' => 'encrypted','comment' => 'encrypted','numeric_value' => 'float','entered_at' => 'datetime','delta_flag' => 'boolean','delta_previous' => 'float','delta_change_percent' => 'float'];
    }
}
