<?php

namespace App\Modules\Clinical\Models;

use App\Support\Tenancy\TenantRecord;

class ReferralAttachment extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['referral_id','original_name','mime','size_bytes','sha256','storage_path','uploaded_by'];

    protected $hidden = ['storage_path'];
}
