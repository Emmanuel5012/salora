<?php

namespace App\Modules\Inventory\Models;

use App\Support\Tenancy\TenantRecord;

class GoodsReceivedNote extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['purchase_order_id','location_id','grn_number','received_by','notes','received_at'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
