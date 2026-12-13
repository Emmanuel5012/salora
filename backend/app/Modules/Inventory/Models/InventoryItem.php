<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class InventoryItem extends TenantRecord
{
    use Auditable;

    protected $fillable = ['category_id','code','name','type','unit','reorder_level','track_expiry','is_active'];

    protected function casts(): array
    {
        return ['reorder_level' => 'string', 'track_expiry' => 'boolean', 'is_active' => 'boolean'];
    }
}
