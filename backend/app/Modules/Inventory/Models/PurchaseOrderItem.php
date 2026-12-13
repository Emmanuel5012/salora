<?php

namespace App\Modules\Inventory\Models;

use App\Support\Tenancy\TenantRecord;

class PurchaseOrderItem extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['purchase_order_id','item_id','quantity_ordered','quantity_received','unit_cost_minor'];

    protected function casts(): array
    {
        return ['quantity_ordered' => 'string', 'quantity_received' => 'string'];
    }
}
