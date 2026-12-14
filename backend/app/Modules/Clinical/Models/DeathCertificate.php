<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class DeathCertificate extends TenantRecord
{
    use Auditable;

    protected $fillable = ['death_record_id','patient_id','number','immediate_cause','antecedent_cause','underlying_cause','underlying_code','contributing_conditions','manner',
        'coroner_referral_required','certified_by','certified_at','active_key','voided_at','voided_by','void_reason'];

    protected function casts(): array
    {
        return ['immediate_cause' => 'encrypted', 'antecedent_cause' => 'encrypted', 'underlying_cause' => 'encrypted', 'contributing_conditions' => 'encrypted',
            'coroner_referral_required' => 'boolean', 'certified_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['death_record_id','patient_id','number','underlying_code','manner','coroner_referral_required','certified_by','certified_at','voided_at','voided_by'];
    }
}
