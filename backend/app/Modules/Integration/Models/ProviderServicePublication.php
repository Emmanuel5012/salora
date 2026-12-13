<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ProviderServicePublication extends Model
{
    use HasUlids;

    public const KINDS = ['service', 'lab_test', 'diagnostic', 'pharmacy', 'department', 'doctor', 'insurer'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'availability_hint' => 'array', 'is_active' => 'boolean'];
    }
}
