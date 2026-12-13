<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class MarketplaceMedicine extends TenantRecord
{
    use Auditable;

    protected $fillable = ['profile_id', 'medication_id', 'public_name', 'requires_prescription'];

    protected function casts(): array
    {
        return ['requires_prescription' => 'boolean', 'checked_at' => 'datetime'];
    }
}
