<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An environment of an instance (production, staging, training) and where traffic for it is routed. Holds no secrets. */
class DeploymentEnvironment extends Model
{
    use HasUlids;

    public const KINDS = ['production', 'staging', 'training'];

    protected $fillable = ['instance_id', 'kind', 'base_url', 'api_base_url', 'edge_hostname', 'edge_addresses', 'database_ref'];

    protected function casts(): array
    {
        return ['edge_addresses' => 'array'];
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(DeploymentInstance::class, 'instance_id');
    }
}
