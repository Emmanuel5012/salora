<?php

namespace App\Support\Tenancy;

use App\Modules\Platform\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Apply to every tenant-owned model. `organization_id` must NOT be in $fillable:
 * it is set from the server-side tenant context, never from request input.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model) {
            $context = app(TenantContext::class);

            if ($model->getAttribute('organization_id') === null) {
                $model->setAttribute('organization_id', $context->requireId());

                return;
            }

            if (! $context->bypassing() && $model->getAttribute('organization_id') !== $context->id()) {
                throw new TenantViolation('Cannot create a record for a different organization.');
            }
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('organization_id')) {
                throw new LogicException('organization_id is immutable.');
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
