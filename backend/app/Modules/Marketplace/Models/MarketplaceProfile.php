<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class MarketplaceProfile extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','display_name','facility_type','summary','description','state','lga','city','address_line','latitude','longitude','phone','email','website','opening_hours','emergency_services','insurers_accepted','accepts_booking_requests','online_booking'];

    protected function casts(): array
    {
        return ['opening_hours'=>'array','insurers_accepted'=>'array','emergency_services'=>'boolean','verified'=>'boolean','accepts_booking_requests'=>'boolean','online_booking'=>'boolean','published_at'=>'datetime','verified_at'=>'datetime','latitude'=>'float','longitude'=>'float'];
    }

    /** Profiles the public may see: published, and the organization is active and still holds the marketplace module. */
    public function scopeListed($q)
    {
        return $q->where('marketplace_profiles.status', 'published')
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('facilities')->whereColumn('facilities.id', 'marketplace_profiles.facility_id')->where('facilities.status', 'active'))
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('organizations')->whereColumn('organizations.id', 'marketplace_profiles.organization_id')->whereIn('organizations.status', \App\Modules\Platform\Models\Organization::ACTIVE_STATUSES))
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('organization_modules')->join('modules', 'modules.id', '=', 'organization_modules.module_id')
                ->whereColumn('organization_modules.organization_id', 'marketplace_profiles.organization_id')->where('modules.code', 'marketplace')
                ->where(fn ($e) => $e->whereNull('organization_modules.expires_at')->orWhere('organization_modules.expires_at', '>', now())));
    }
}
