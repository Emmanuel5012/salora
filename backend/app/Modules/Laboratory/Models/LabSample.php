<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabSample extends TenantRecord
{
    use Auditable;

    protected $fillable = ['request_id','accession_number','specimen_type','status','collected_at','collected_by','received_at','received_by','rejection_reason'];

    protected function casts(): array
    {
        return ['collected_at' => 'datetime','received_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['request_id','accession_number','specimen_type','collected_at','collected_by','received_at','received_by'];
    }
}
