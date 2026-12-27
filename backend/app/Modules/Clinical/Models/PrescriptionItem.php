<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Builder;

class PrescriptionItem extends TenantRecord
{
    use Auditable;

    protected $fillable = ['prescription_id','medication_id','medication_name','dose','route','frequency','duration_days','quantity','instructions'];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'stopped_at' => 'datetime', 'stop_reason' => 'encrypted'];
    }

    protected function auditClear(): ?array
    {
        return ['prescription_id','medication_id','stopped_at','stopped_by'];
    }

    /** What a doctor has not ended. */
    public function scopeGoingOn(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }
}
