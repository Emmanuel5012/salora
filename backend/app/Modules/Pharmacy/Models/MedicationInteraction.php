<?php

namespace App\Modules\Pharmacy\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class MedicationInteraction extends TenantRecord
{
    use Auditable;

    protected $fillable = ['ingredient_a','ingredient_b','severity','description','source','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
