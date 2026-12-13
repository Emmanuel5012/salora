<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Modules\Patients\Models\Patient;
use Illuminate\Support\Facades\Gate;

/** Shared by controllers whose records belong to a facility. Expects $this->tenant (TenantContext). */
trait ScopesToFacilities
{
    protected function limitFacilities($query, string $column = 'facility_id'): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn($column, $ids);
        }
    }

    /** A record at a facility the caller cannot access does not exist as far as they are concerned. */
    protected function facilityOr404(string $facilityId): void
    {
        abort_unless($this->tenant->membership()->canAccessFacility($facilityId), 404);
    }

    /** Clinical free text (reasons, complaints, summaries) is for clinical staff; bed managers and administrators do not read it. */
    protected function canReadClinical(): bool
    {
        return Gate::allows('encounters.manage');
    }

    /** @return array<string, array{id:string, mrn:?string, name:string}> */
    protected function patientSummaries(iterable $ids): array
    {
        $ids = collect($ids)->filter()->unique()->values()->all();

        return $ids === [] ? [] : Patient::query()->whereIn('id', $ids)->get()->mapWithKeys(fn ($p) => [$p->id => ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName()]])->all();
    }
}
