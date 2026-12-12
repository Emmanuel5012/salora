<?php

namespace App\Modules\Radiology\Models;

use App\Support\Tenancy\TenantRecord;

class ImagingReportSignature extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'imaging_report_signatures';

    protected $fillable = ['version_id','signed_by','signed_at'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }
}
