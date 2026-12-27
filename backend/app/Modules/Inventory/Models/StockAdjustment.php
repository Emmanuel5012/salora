<?php

namespace App\Modules\Inventory\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class StockAdjustment extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['location_id','item_id','batch_id','quantity_delta','reason_code','note','actor_user_id'];

    protected function casts(): array
    {
        return ['quantity_delta' => 'string'];
    }
}
