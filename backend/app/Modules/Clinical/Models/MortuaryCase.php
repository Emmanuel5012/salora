<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class MortuaryCase extends TenantRecord
{
    use Auditable;

    protected $fillable = ['death_record_id','patient_id','facility_id','tag_number','status','location','belongings','hold_reason','hold_note','received_by','received_at',
        'released_at','released_by','released_to_name','released_to_relationship','released_to_id','active_key'];

    protected function casts(): array
    {
        return ['belongings' => 'encrypted', 'released_to_id' => 'encrypted', 'received_at' => 'datetime', 'released_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['death_record_id','patient_id','facility_id','tag_number','status','location','hold_reason','received_by','received_at','released_at','released_by'];
    }
}
