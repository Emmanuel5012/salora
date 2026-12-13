<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class PurchaseRequest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','requested_by','status','notes','decided_by','decided_at','decision_note'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }
}
