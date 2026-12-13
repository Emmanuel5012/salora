<?php

namespace App\Modules\Inventory\Models;

use App\Support\Tenancy\TenantRecord;

class StockBalance extends TenantRecord
{
    protected $fillable = ['item_id','batch_id','location_id','quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'string'];
    }
}
