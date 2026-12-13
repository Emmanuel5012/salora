<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ProviderBookingRequest extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected $hidden = ['requester_name', 'phone', 'phone_hash', 'note'];

    protected function casts(): array
    {
        return ['requester_name' => 'encrypted', 'phone' => 'encrypted', 'note' => 'encrypted', 'preferred_date' => 'date:Y-m-d', 'consent_at' => 'datetime', 'expires_at' => 'datetime',
            'confirmed_for' => 'datetime', 'proposed_for' => 'datetime', 'decided_at' => 'datetime', 'purged_at' => 'datetime'];
    }
}
