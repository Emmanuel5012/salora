<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientAccess;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

/**
 * Encounter-level access: the user must work at the encounter's facility (so a care relationship
 * at facility A never exposes the visit records of facility B). Break-glass reads are allowed and flagged;
 * every write needs normal access.
 */
class ClinicalAccess
{
    public function __construct(private readonly TenantContext $tenant, private readonly PatientAccess $access) {}

    /** @return array{0: Encounter, 1: string} the encounter and the access mode ('normal'|'break_glass') */
    public function encounter(User $user, string $encounterId, string $permission, bool $write = false): array
    {
        Gate::authorize($permission);
        $encounter = Encounter::query()->findOrFail($encounterId);
        $mode = $this->modeFor($user, $encounter->facility_id, $encounter->patient_id);

        abort_if($mode === null, 404);
        abort_if($write && $mode !== 'normal', 403, 'Emergency access is read-only.');

        return [$encounter, $mode];
    }

    public function modeFor(User $user, string $facilityId, string $patientId): ?string
    {
        if ($this->tenant->membership()->canAccessFacility($facilityId)) {
            return 'normal';
        }
        $patient = Patient::query()->find($patientId);

        return $patient && $this->access->hasBreakGlass($user, $patient) ? 'break_glass' : null;
    }
}
