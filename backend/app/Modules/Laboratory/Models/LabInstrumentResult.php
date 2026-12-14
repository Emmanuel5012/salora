<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabInstrumentResult extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['instrument_id','accession_number','parameter_code','value','unit','measured_at','status','request_item_id','parameter_id','received_by','decided_by','decided_at','reject_reason'];

    protected function casts(): array
    {
        return ['value' => 'encrypted', 'measured_at' => 'datetime', 'decided_at' => 'datetime'];
    }
}
