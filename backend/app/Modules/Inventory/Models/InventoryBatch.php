<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class InventoryBatch extends TenantRecord
{
    use Auditable;

    protected $fillable = ['item_id','batch_number','expiry_date','supplier_id','unit_cost_minor'];

    protected function casts(): array
    {
        return ['expiry_date' => 'date:Y-m-d'];
    }
}
