<?php

namespace App\Modules\Pharmacy\Models;

use App\Support\Tenancy\TenantRecord;

class PrescriptionVerification extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['prescription_id','outcome','pharmacist_user_id','notes','warnings','override_reason'];

    protected function casts(): array
    {
        return ['notes' => 'encrypted', 'warnings' => 'array', 'override_reason' => 'encrypted'];
    }
}
