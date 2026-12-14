<?php

namespace App\Modules\Communication\Models;

use App\Support\Tenancy\TenantRecord;

class UserNotification extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'user_notifications';

    protected $fillable = ['user_id','facility_id','kind','title','body','entity_type','entity_id','read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
