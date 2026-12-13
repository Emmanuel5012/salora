<?php

namespace App\Modules\Finance\Models;

use App\Support\Tenancy\TenantRecord;

class ClaimSettlement extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['claim_id','amount_minor','reference','recorded_by','journal_entry_id'];

    protected function casts(): array
    {
        return ['amount_minor'=>'integer'];
    }
}
