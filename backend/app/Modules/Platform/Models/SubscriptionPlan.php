<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    protected $fillable = ['code', 'name', 'billing_interval', 'price_minor', 'currency', 'limits', 'included_modules', 'is_public'];

    protected function casts(): array
    {
        return ['limits' => 'array', 'included_modules' => 'array', 'is_public' => 'boolean', 'price_minor' => 'integer'];
    }
}
