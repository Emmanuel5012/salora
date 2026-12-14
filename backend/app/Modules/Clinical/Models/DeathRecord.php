<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class DeathRecord extends TenantRecord
{
    use Auditable;

    protected $fillable = ['patient_id','facility_id','encounter_id','admission_id','ed_visit_id','died_at','place','cause_of_death','certified_by','active_key','next_of_kin_notified_at','next_of_kin_notified_by','next_of_kin_notified_count',
        'reversed_at','reversed_by','reversal_reason','effects'];

    protected function casts(): array
    {
        return ['cause_of_death' => 'encrypted', 'died_at' => 'datetime', 'reversed_at' => 'datetime', 'effects' => 'array', 'next_of_kin_notified_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['patient_id','facility_id','encounter_id','admission_id','ed_visit_id','died_at','place','certified_by','reversed_at','reversed_by'];
    }
}
