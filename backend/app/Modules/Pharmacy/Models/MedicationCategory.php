<?php

namespace App\Modules\Pharmacy\Models;

use App\Support\Tenancy\TenantRecord;

class MedicationCategory extends TenantRecord
{
    protected $fillable = ['name'];
}
