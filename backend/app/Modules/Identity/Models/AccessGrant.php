<?php

namespace App\Modules\Identity\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class AccessGrant extends Model
{
    use Auditable, BelongsToTenant, HasUlids;

    protected $fillable = ['grantee_user_id', 'kind', 'scope', 'scope_id', 'justification', 'starts_at', 'expires_at'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime', 'expires_at' => 'datetime', 'approved_at' => 'datetime',
            'revoked_at' => 'datetime', 'reviewed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null
            && $this->starts_at->isPast()
            && $this->expires_at->isFuture()
            // support grants need explicit approval; break-glass is immediate (and reviewed afterwards)
            && ($this->kind !== 'support' || $this->approved_at !== null);
    }
}
