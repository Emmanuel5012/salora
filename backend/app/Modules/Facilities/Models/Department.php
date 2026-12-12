<?php

namespace App\Modules\Facilities\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use Auditable, BelongsToTenant, HasUlids, SoftDeletes;

    protected $fillable = ['facility_id', 'name', 'code', 'status'];

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }
}
