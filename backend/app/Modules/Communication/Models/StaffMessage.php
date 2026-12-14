<?php

namespace App\Modules\Communication\Models;

use App\Support\Tenancy\TenantRecord;

class StaffMessage extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'staff_messages';

    protected $fillable = ['thread_id','from_user_id','to_user_id','subject','body','read_at'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
