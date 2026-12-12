<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class LoginLog extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $guarded = [];

    public static function record(string $email, string $outcome, ?int $userId = null, ?string $reason = null): self
    {
        return static::query()->create([
            'user_id' => $userId,
            'email_attempted' => mb_strtolower($email),
            'outcome' => $outcome,
            'reason' => $reason,
            'ip' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 250),
        ]);
    }
}
