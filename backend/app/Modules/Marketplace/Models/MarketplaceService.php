<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class MarketplaceService extends TenantRecord
{
    use Auditable;

    protected $fillable = ['profile_id','name','category','description','price_from_minor','prep_instructions','turnaround_hours','is_active','online_price_minor'];

    protected function casts(): array
    {
        return ['is_active'=>'boolean','price_from_minor'=>'integer','online_price_minor'=>'integer'];
    }
}
