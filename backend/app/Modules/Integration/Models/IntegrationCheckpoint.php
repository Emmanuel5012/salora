<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class IntegrationCheckpoint extends Model
{
    use HasUlids;

    protected $table = 'integration_sync_checkpoints';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_success_at' => 'datetime', 'last_full_sync_at' => 'datetime'];
    }
}
