<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class PurchaseOrder extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','supplier_id','request_id','po_number','status','created_by','approved_by','approved_at','expected_date','currency','total_minor','notes'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'expected_date' => 'date:Y-m-d'];
    }
}
