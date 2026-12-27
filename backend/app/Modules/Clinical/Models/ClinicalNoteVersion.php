<?php

namespace App\Modules\Clinical\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class ClinicalNoteVersion extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['note_id','version_no','content','kind','author_user_id','prev_hash','content_hash'];

    protected function casts(): array
    {
        return ['content' => 'encrypted'];
    }
}
