<?php

namespace App\Modules\Platform\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Facilities\Models\Facility;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    use Auditable, HasUlids;

    public const ACTIVE_STATUSES = ['pending', 'verified'];

    protected $fillable = ['name', 'legal_name', 'slug', 'type', 'country_code', 'timezone', 'default_currency'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'demo_expires_at' => 'datetime'];
    }

    public function isDemo(): bool
    {
        return $this->demo_expires_at !== null;
    }

    public function demoExpired(): bool
    {
        return $this->isDemo() && $this->demo_expires_at->lte(now());
    }

    /** Suspended and closed organizations cannot be operated on by their members. */
    public function isOperational(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function facilities(): HasMany
    {
        return $this->hasMany(Facility::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function modules(): BelongsToMany
    {
        return $this->belongsToMany(Module::class, 'organization_modules')->withPivot(['source', 'enabled_at', 'expires_at']);
    }

    /** The modules the organization can use today. */
    public function activeModules(): BelongsToMany
    {
        return $this->modules()->where(fn ($q) => $q->whereNull('organization_modules.expires_at')->orWhere('organization_modules.expires_at', '>', now()));
    }

    public function hasModule(string $code): bool
    {
        return $this->activeModules()->where('modules.code', $code)->exists();
    }
}
