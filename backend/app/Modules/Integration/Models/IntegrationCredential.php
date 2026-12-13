<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class IntegrationCredential extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected $hidden = ['secret_hash', 'secret_encrypted'];

    protected function casts(): array
    {
        return ['secret_encrypted' => 'encrypted', 'expires_at' => 'datetime', 'rotated_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function isValid(): bool
    {
        return in_array($this->status, ['active', 'next'], true) && (! $this->expires_at || $this->expires_at->isFuture());
    }
}
