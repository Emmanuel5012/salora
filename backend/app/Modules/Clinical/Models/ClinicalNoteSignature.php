<?php

namespace App\Modules\Clinical\Models;

use App\Support\Tenancy\TenantRecord;

class ClinicalNoteSignature extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['version_id','signed_by','signed_at','content_hash'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }
}
