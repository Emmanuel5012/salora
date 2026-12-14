<?php

namespace App\Modules\Platform\Models;

use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use Auditable, HasUlids;

    protected $fillable = ['plan_id', 'status', 'trial_ends_at', 'current_period_start', 'current_period_end', 'cancel_at', 'entitlement_overrides'];

    protected function casts(): array
    {
        return [
            'entitlement_overrides' => 'array', 'trial_ends_at' => 'datetime', 'current_period_start' => 'datetime',
            'current_period_end' => 'datetime', 'cancel_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }
}
