<?php

namespace App\Modules\Clinical\Models;

use App\Support\Tenancy\TenantRecord;

class MedicationAdministration extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'medication_administrations';

    protected $fillable = ['prescription_item_id','patient_id','status','dose_given','administered_at','administered_by','witnessed_by','reason','corrects_id'];

    protected function casts(): array
    {
        return ['administered_at' => 'datetime'];
    }
}
