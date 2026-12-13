<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A hospital deployment's authenticated link to the hub. Not tenant-scoped: always reached through its own id (token) or its organization_id. */
class IntegrationConnection extends Model
{
    use HasUlids;

    public const TRANSPORTS = ['in_process', 'pull_connector', 'push_webhook'];

    public const STATUSES = ['pending', 'active', 'degraded', 'offline', 'suspended', 'revoked'];

    public const SCOPES = ['profile:write', 'catalogue:write', 'availability:write', 'events:read', 'bookings:read', 'bookings:write', 'payments:write', 'notifications:write', 'health:write', 'credentials:rotate'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'mtls_required' => 'boolean', 'last_heartbeat_at' => 'datetime', 'last_success_at' => 'datetime'];
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(IntegrationCredential::class, 'connection_id');
    }

    public function isUsable(): bool
    {
        return in_array($this->status, ['active', 'degraded', 'offline'], true);
    }
}
