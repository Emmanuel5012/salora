<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Supplier extends TenantRecord
{
    use Auditable;

    protected $fillable = ['name','contact_name','phone','email','address','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
