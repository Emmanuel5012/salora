<?php

namespace App\Modules\Identity\Models;

use App\Models\User;
use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Platform\Models\Organization;
use App\Support\Tenancy\BelongsToTenant;
use App\Support\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationMembership extends Model
{
    use Auditable, BelongsToTenant, HasUlids;

    protected $fillable = ['user_id', 'status', 'is_default'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** All of a user's memberships across organizations (identity-level lookup, bypasses the tenant scope). */
    public static function forUser(int $userId): Builder
    {
        return static::query()->withoutGlobalScope(TenantScope::class)->where('user_id', $userId);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Facility ids this membership is explicitly assigned to. */
    public function assignedFacilityIds(): array
    {
        return \DB::table('user_facilities')->where('membership_id', $this->id)->pluck('facility_id')->all();
    }

    /**
     * Facility access rule:
     *  - holders of `facilities.access_all` (org-wide roles) may access every facility of the organization;
     *  - everyone else only the facilities they are explicitly assigned to (none assigned = no facility access).
     *
     * @return array<int,string>|null null means "all facilities of the organization"
     */
    public function accessibleFacilityIds(): ?array
    {
        if ($this->user->can(config('salora.org_wide_role_permission'))) {
            return null;
        }

        return $this->assignedFacilityIds();
    }

    public function canAccessFacility(string $facilityId): bool
    {
        $ids = $this->accessibleFacilityIds();

        return $ids === null || in_array($facilityId, $ids, true);
    }
}
