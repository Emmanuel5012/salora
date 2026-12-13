<?php

namespace App\Modules\Pharmacy\Models;

use App\Support\Tenancy\TenantRecord;

class MedicationIngredient extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['medication_id','name','strength'];
}
