<?php

namespace App\Modules\Radiology\Models;

use App\Support\Tenancy\TenantRecord;

class ImagingReportVersion extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'imaging_report_versions';

    protected $fillable = ['report_id','version_no','findings','impression','kind','amendment_reason','author_user_id'];

    protected function casts(): array
    {
        return ['findings' => 'encrypted','impression' => 'encrypted'];
    }
}
