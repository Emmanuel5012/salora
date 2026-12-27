<?php

namespace App\Modules\Operations\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class CaseSupply extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['case_id','item_id','batch_id','location_id','quantity','issued_by'];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'created_at' => 'datetime'];
    }
}
