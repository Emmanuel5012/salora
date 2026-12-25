<?php

namespace App\Modules\Marketplace\Models;

use App\Support\Tenancy\TenantRecord;

class BookingRequest extends TenantRecord
{
    protected $fillable = ['profile_id','provider_id','service_id','requester_name','phone','phone_hash','note','preferred_date','preferred_window','notice_version'];

    protected function casts(): array
    {
        return ['requester_name'=>'encrypted','phone'=>'encrypted','note'=>'encrypted','preferred_date'=>'date:Y-m-d','consent_at'=>'datetime','confirmed_for'=>'datetime','decided_at'=>'datetime','purged_at'=>'datetime','slot_starts_at'=>'datetime','slot_ends_at'=>'datetime','pay_before'=>'datetime','price_minor'=>'integer'];
    }
}
