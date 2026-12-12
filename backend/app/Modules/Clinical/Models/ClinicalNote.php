<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class ClinicalNote extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','type','author_user_id'];


    protected function auditClear(): ?array
    {
        return ['type','author_user_id','encounter_id'];
    }
}
