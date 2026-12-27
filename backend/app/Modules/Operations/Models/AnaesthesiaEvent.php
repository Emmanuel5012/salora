<?php

namespace App\Modules\Operations\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class AnaesthesiaEvent extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['record_id','occurred_at','kind','label','value','unit','note','recorded_by'];

    protected function casts(): array
    {
        return ['note' => 'encrypted', 'occurred_at' => 'datetime', 'value' => 'float'];
    }
}
