<?php

namespace App\Modules\Sync\Models;

use App\Support\Tenancy\TenantRecord;

class SyncDevice extends TenantRecord
{
    protected $fillable = ['user_id', 'name', 'platform', 'facility_ids'];

    protected $hidden = ['token_id'];

    protected function casts(): array
    {
        return ['facility_ids' => 'array', 'approved_at' => 'datetime', 'revoked_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }
}
