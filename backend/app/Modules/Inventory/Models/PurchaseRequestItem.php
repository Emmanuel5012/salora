<?php

namespace App\Modules\Inventory\Models;

use App\Support\Tenancy\TenantRecord;

class PurchaseRequestItem extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['request_id','item_id','quantity','notes'];

    protected function casts(): array
    {
        return ['quantity' => 'string'];
    }
}
