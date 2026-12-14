<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class CaseSupply extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['case_id','item_id','batch_id','location_id','quantity','issued_by'];

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }
}
