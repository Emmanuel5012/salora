<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Queue extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','department_id','name','status'];


}
