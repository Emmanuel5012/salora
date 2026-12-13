<?php

namespace App\Modules\Sync\Models;

use App\Support\Tenancy\TenantRecord;

class SyncConflict extends TenantRecord
{
    protected $fillable = ['device_id', 'mutation_id', 'type', 'reason'];

    protected function casts(): array
    {
        return ['client_payload' => 'encrypted:array', 'server_state' => 'encrypted:array', 'resolved_at' => 'datetime'];
    }
}
