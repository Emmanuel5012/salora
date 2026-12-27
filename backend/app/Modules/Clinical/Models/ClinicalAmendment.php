<?php

namespace App\Modules\Clinical\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class ClinicalAmendment extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['note_id','amends_version_id','new_version_id','reason','amended_by'];

}
