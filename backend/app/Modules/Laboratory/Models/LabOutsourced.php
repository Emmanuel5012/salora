<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabOutsourced extends TenantRecord
{
    protected $table = 'lab_outsourced';


    protected $fillable = ['request_item_id','facility_id','lab_name','tracking_ref','sent_at','sent_by','expected_back_on','status','received_at','received_by','note','open_key'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'received_at' => 'datetime', 'expected_back_on' => 'date:Y-m-d'];
    }
}
