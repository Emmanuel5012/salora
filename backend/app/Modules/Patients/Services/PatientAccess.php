<?php

namespace App\Modules\Patients\Services;

use App\Models\User;
use App\Modules\Identity\Models\AccessGrant;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Patients\Models\Patient;
use App\Modules\Scheduling\Models\Appointment;
use Illuminate\Support\Facades\DB;

/**
 * Who may open a patient's CLINICAL history (allergies, conditions, alerts, documents).
 * Demographics are shared across the organization's facilities; clinical data is not.
 *
 * Returns 'normal' (the user works at a facility that has a care relationship with the patient),
 * 'break_glass' (read-only emergency override, must be audited as such) or null (no access).
 */
class PatientAccess
{
    public function clinicalAccess(User $user, OrganizationMembership $membership, Patient $patient): ?string
    {
        if (! $user->can('patient-history.view')) {
            return null;
        }

        return $this->careAccess($user, $membership, $patient);
    }

    /** Same rule without a permission check; callers authorize the specific permission themselves. */
    public function careAccess(User $user, OrganizationMembership $membership, Patient $patient): ?string
    {
        $facilityIds = $membership->accessibleFacilityIds();
        if ($facilityIds === null || $this->hasCareRelationship($patient, $facilityIds)) {
            return 'normal';
        }

        return $this->hasBreakGlass($user, $patient) ? 'break_glass' : null;
    }

    public function hasCareRelationship(Patient $patient, array $facilityIds): bool
    {
        if (in_array($patient->registered_facility_id, $facilityIds, true)) {
            return true;
        }
        if (Appointment::query()->where('patient_id', $patient->id)->whereIn('facility_id', $facilityIds)->exists()) {
            return true;
        }

        if (DB::table('encounters')->where('organization_id', $patient->organization_id)->where('patient_id', $patient->id)->whereIn('facility_id', $facilityIds)->exists()) {
            return true;
        }

        // Somebody who was brought in, lies in a bed or is operated on here may never have had an appointment here. Those who treat them have to see the allergies.
        foreach (['ed_visits', 'admissions', 'surgical_cases'] as $care) {
            if (DB::table($care)->where('organization_id', $patient->organization_id)->where('patient_id', $patient->id)->whereIn('facility_id', $facilityIds)->exists()) {
                return true;
            }
        }

        return DB::table('queue_entries')
            ->join('queues', 'queues.id', '=', 'queue_entries.queue_id')
            ->where('queue_entries.organization_id', $patient->organization_id)
            ->where('queue_entries.patient_id', $patient->id)
            ->whereIn('queues.facility_id', $facilityIds)
            ->exists();
    }

    public function hasBreakGlass(User $user, Patient $patient): bool
    {
        return AccessGrant::query()
            ->where('grantee_user_id', $user->id)->where('kind', 'break_glass')
            ->where('scope', 'patient')->where('scope_id', $patient->id)
            ->whereNull('revoked_at')->where('starts_at', '<=', now())->where('expires_at', '>', now())
            ->exists();
    }
}
