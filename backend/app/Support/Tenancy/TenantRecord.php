<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Base class for tenant-owned records: ULID key, tenant scope, organization_id never mass-assignable. */
abstract class TenantRecord extends Model
{
    use BelongsToTenant, HasUlids;
}
