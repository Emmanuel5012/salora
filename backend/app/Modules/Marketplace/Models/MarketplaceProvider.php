<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class MarketplaceProvider extends TenantRecord
{
    use Auditable;

    protected $fillable = ['profile_id','full_name','title','specialty','bio','languages','years_experience','licence_body','consent_recorded','is_active','membership_id'];

    protected function casts(): array
    {
        return ['languages'=>'array','consent_recorded'=>'boolean','is_active'=>'boolean','consent_recorded_at'=>'datetime'];
    }
}
