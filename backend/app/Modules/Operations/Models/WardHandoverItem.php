<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class WardHandoverItem extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['handover_id','admission_id','patient_id','situation','background','assessment','recommendation','risk'];

    protected function casts(): array
    {
        return ['situation' => 'encrypted', 'background' => 'encrypted', 'assessment' => 'encrypted', 'recommendation' => 'encrypted'];
    }
}
