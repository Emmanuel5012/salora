<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One running installation. The shared cloud is one instance with many organizations; a dedicated or hospital-owned install has one organization. */
class DeploymentInstance extends Model
{
    use HasUlids;

    public const MODELS = ['shared_saas', 'dedicated_cloud', 'on_premises'];

    protected $fillable = ['name', 'model', 'region', 'hosting_contact'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function environments(): HasMany
    {
        return $this->hasMany(DeploymentEnvironment::class, 'instance_id');
    }

    public function organizations(): HasMany
    {
        return $this->hasMany(Organization::class, 'deployment_instance_id');
    }
}
