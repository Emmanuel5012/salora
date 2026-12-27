<?php

namespace App\Modules\Finance\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class JournalEntry extends TenantRecord
{
    use StampsCreation;

    protected const STAMPED = 'posted_at';

    public $timestamps = false;

    protected $fillable = ['facility_id','description','source_type','source_id','idempotency_key','reverses_entry_id','total_minor','posted_by'];

    protected function casts(): array
    {
        return ['total_minor'=>'integer', 'posted_at'=>'datetime'];
    }
}
