<?php

namespace App\Modules\Inventory\Models;

use App\Support\Tenancy\TenantRecord;

class GoodsReceivedItem extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['grn_id','po_item_id','item_id','batch_id','quantity','unit_cost_minor'];

    protected function casts(): array
    {
        return ['quantity' => 'string'];
    }
}
