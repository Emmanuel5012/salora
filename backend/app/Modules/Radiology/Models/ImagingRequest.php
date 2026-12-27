<?php

namespace App\Modules\Radiology\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Builder;

class ImagingRequest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','service_id','service_name','price_minor','ordered_by','external_requester','priority','status','clinical_indication','pregnancy_checked','scheduled_at','cancel_reason'];

    /** What a request can wait for, in the order in which it happens. */
    public const STEPS = ['examine', 'finish', 'report', 'sign'];

    /** Requests that wait for one step (or for any, with 'open'), or whose report is ready ('reported'). */
    public function scopeNeeding(Builder $query, string $step): void
    {
        $report = fn ($q) => $q->from('imaging_studies as s')->join('imaging_reports as r', 'r.study_id', '=', 's.id')->whereColumn('s.request_id', 'imaging_requests.id');

        match ($step) {
            'examine' => $query->whereIn('imaging_requests.status', ['ordered', 'scheduled']),
            'finish' => $query->where('imaging_requests.status', 'in_progress'),
            'report' => $query->where('imaging_requests.status', 'performed')->whereNotExists($report),
            'sign' => $query->where('imaging_requests.status', 'performed')->whereExists($report),
            'reported' => $query->where('imaging_requests.status', 'reported'),
            default => $query->whereIn('imaging_requests.status', ['ordered', 'scheduled', 'in_progress', 'performed']),
        };
    }

    protected function casts(): array
    {
        return ['clinical_indication' => 'encrypted','pregnancy_checked' => 'boolean','scheduled_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','encounter_id','service_id','service_name','ordered_by','priority','scheduled_at'];
    }
}
