<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A hostname an organization wants to use. It routes only while status is 'active'. This model is deliberately NOT tenant-scoped: the
 * registry is consulted before any tenant is known (to answer "whose domain is this?"), so every caller that acts for an organization
 * must filter by organization_id itself (the controllers do, and a test proves it).
 */
class TenantDomain extends Model
{
    use HasUlids;

    public const PURPOSES = ['staff_portal', 'patient_portal', 'appointments', 'public_profile'];

    public const STATUSES = ['pending_verification', 'ownership_verified', 'certificate_pending', 'active', 'suspended', 'failed', 'removed'];

    protected $guarded = ['id'];

    protected $hidden = ['verification_token'];

    protected function casts(): array
    {
        return [
            'verification_token' => 'encrypted',
            'verification_expires_at' => 'datetime', 'ownership_verified_at' => 'datetime', 'routing_verified_at' => 'datetime',
            'certificate_expires_at' => 'datetime', 'certificate_checked_at' => 'datetime',
            'activated_at' => 'datetime', 'suspended_at' => 'datetime', 'removed_at' => 'datetime', 'released_after' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(DeploymentEnvironment::class, 'environment_id');
    }

    public function isPrimary(): bool
    {
        return $this->primary_slot !== null;
    }

    public function bothProofsDone(): bool
    {
        return $this->ownership_verified_at !== null && $this->routing_verified_at !== null;
    }
}
