<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Builder;

class LabRequest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','ordered_by','external_requester','priority','status','clinical_notes','cancel_reason','request_number','duplicate_override_reason'];

    protected function casts(): array
    {
        return ['clinical_notes' => 'encrypted', 'duplicate_override_reason' => 'encrypted'];
    }

    /** The steps of the bench, in order. One request can be waiting at several of them at once. */
    public const STEPS = ['collect', 'receive', 'enter', 'verify'];

    /**
     * Open requests with work left at one step (or at any, with 'open'). The conditions are those LabWorkflow checks when the step is done:
     * a test needs a live sample of its own specimen type, so a rejected sample puts its request back to 'collect'.
     */
    public function scopeNeeding(Builder $query, string $step): void
    {
        $query->whereIn('lab_requests.status', ['ordered', 'collected', 'in_progress']);
        $sample = fn (array $statuses) => fn ($q) => $q->from('lab_samples as s')->whereColumn('s.request_id', 'i.request_id')->whereColumn('s.specimen_type', 't.specimen_type')->whereIn('s.status', $statuses);
        $pending = fn ($q) => $q->from('lab_request_items as i')->join('lab_tests as t', 't.id', '=', 'i.test_id')->whereColumn('i.request_id', 'lab_requests.id')->where('i.status', 'pending');

        match ($step) {
            'collect' => $query->whereExists(fn ($q) => $pending($q)->whereNotExists($sample(['collected', 'received', 'processing', 'stored']))),
            'receive' => $query->whereExists(fn ($q) => $q->from('lab_samples as s')->whereColumn('s.request_id', 'lab_requests.id')->where('s.status', 'collected')),
            'enter' => $query->whereExists(fn ($q) => $pending($q)->whereExists($sample(['received', 'processing']))),
            'verify' => $query->whereExists(fn ($q) => $q->from('lab_request_items as i')->whereColumn('i.request_id', 'lab_requests.id')->where('i.status', 'resulted')),
            default => null,
        };
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','encounter_id','ordered_by','priority','request_number'];
    }
}
