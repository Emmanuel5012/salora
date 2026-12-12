<?php

namespace App\Modules\Facilities\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Facility extends Model
{
    use Auditable, BelongsToTenant, HasUlids;

    // organization_id is deliberately not fillable: it comes from the tenant context.
    protected $fillable = [
        'parent_facility_id', 'name', 'code', 'type', 'address_line', 'city', 'lga', 'state', 'country_code',
        'latitude', 'longitude', 'phone', 'email', 'timezone', 'status',
    ];

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }
}
