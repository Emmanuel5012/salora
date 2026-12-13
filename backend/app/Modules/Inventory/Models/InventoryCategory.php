<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class InventoryCategory extends TenantRecord
{
    use Auditable;

    protected $fillable = ['name'];
}
