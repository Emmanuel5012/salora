<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class BedDayCharge extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['admission_id','ward_id','charge_date','rate_minor','invoice_item_id'];

    protected function casts(): array
    {
        return ['charge_date' => 'date:Y-m-d', 'rate_minor' => 'integer'];
    }
}
