<?php

namespace App\Modules\PatientPortal\Models;

use App\Support\BlindIndex;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * A member of the public who signed up on the website or the patient app. NOT a hospital user: it has no roles, no memberships and its own
 * guard ('patient'), so its tokens are refused on every staff route and staff tokens are refused on every patient route.
 */
class PatientAccount extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = ['first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'sex', 'password'];

    protected $hidden = ['password', 'phone_hash'];

    protected static function booted(): void
    {
        static::creating(fn (self $a) => $a->public_id ??= (string) Str::ulid());
        static::saving(function (self $a) {
            $a->email = mb_strtolower($a->email);
            $a->phone_hash = (string) BlindIndex::phone($a->phone);
        });
    }

    protected function casts(): array
    {
        return ['first_name' => 'encrypted', 'last_name' => 'encrypted', 'phone' => 'encrypted', 'date_of_birth' => 'encrypted', 'password' => 'hashed',
            'consent_at' => 'datetime', 'locked_until' => 'datetime', 'last_login_at' => 'datetime'];
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
