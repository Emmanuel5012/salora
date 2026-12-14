<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class MicroReport extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['request_item_id','version','growth','gram_stain','comment','entered_by','entered_at','supersedes_id','correction_reason'];

    protected function casts(): array
    {
        return ['gram_stain' => 'encrypted', 'comment' => 'encrypted', 'entered_at' => 'datetime'];
    }
}
