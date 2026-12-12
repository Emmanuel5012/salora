<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;

class Module extends Model
{
    protected $fillable = ['code', 'name', 'is_core'];

    protected function casts(): array
    {
        return ['is_core' => 'boolean'];
    }
}
