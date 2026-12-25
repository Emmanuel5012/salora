<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    // is_platform_staff / platform_role / status are NOT mass assignable: set only by trusted server code.
    protected $fillable = ['name', 'email', 'phone', 'password'];

    protected $hidden = ['password', 'remember_token'];

    // Roles and permissions are stored under 'web'. Said here because the bearer-token guard also points at users, and the package would otherwise look under that name.
    protected $guard_name = 'web';

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            $user->public_id ??= (string) Str::ulid();
            $user->email = mb_strtolower($user->email);
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'locked_until' => 'datetime',
            'is_platform_staff' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function hasPlatformPermission(string $permission): bool
    {
        if (! $this->is_platform_staff || ! $this->platform_role) {
            return false;
        }
        $allowed = config("salora.platform_roles.{$this->platform_role}", []);

        return in_array('*', $allowed, true) || in_array($permission, $allowed, true);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
