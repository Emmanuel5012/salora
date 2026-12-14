<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class PublicHoliday extends TenantRecord
{
    protected $fillable = ['holiday_date','name'];

    protected function casts(): array
    {
        return ['holiday_date' => 'date:Y-m-d'];
    }
}
