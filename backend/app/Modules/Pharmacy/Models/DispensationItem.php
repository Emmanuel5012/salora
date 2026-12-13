<?php

namespace App\Modules\Pharmacy\Models;

use App\Support\Tenancy\TenantRecord;

class DispensationItem extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['dispensation_id','prescription_item_id','medication_id','batch_id','quantity','unit_price_minor','witness_user_id'];

    protected function casts(): array
    {
        return ['quantity' => 'string'];
    }
}
