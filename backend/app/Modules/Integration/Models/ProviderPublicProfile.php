<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProviderPublicProfile extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opening_hours' => 'array', 'insurers_accepted' => 'array', 'emergency_services' => 'boolean', 'accepts_booking_requests' => 'boolean', 'verified' => 'boolean',
            'latitude' => 'float', 'longitude' => 'float', 'verified_at' => 'datetime', 'published_at' => 'datetime', 'source_updated_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProviderServicePublication::class, 'profile_id');
    }

    /** What the public may see: published, from a connection that is not suspended or revoked, of an organization that is still active. */
    public function scopeListed($q)
    {
        return $q->where('provider_public_profiles.status', 'published')
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('integration_connections')->whereColumn('integration_connections.id', 'provider_public_profiles.connection_id')->whereIn('integration_connections.status', ['active', 'degraded', 'offline']))
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('organizations')->whereColumn('organizations.id', 'provider_public_profiles.organization_id')->whereIn('organizations.status', \App\Modules\Platform\Models\Organization::ACTIVE_STATUSES));
    }
}
