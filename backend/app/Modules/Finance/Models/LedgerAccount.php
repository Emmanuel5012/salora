<?php

namespace App\Modules\Finance\Models;

use App\Support\Tenancy\TenantRecord;

class LedgerAccount extends TenantRecord
{
    protected $fillable = ['code','name','type'];

    protected function casts(): array
    {
        return [];
    }
}
