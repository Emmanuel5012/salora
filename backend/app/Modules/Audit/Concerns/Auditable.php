<?php

namespace App\Modules\Audit\Concerns;

use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/** Records created/updated/deleted events (with old and new values) into the audit chain. */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (Model $m) => app(AuditLogger::class)->recordModel('created', $m, ['new' => $m->getAttributes()]));

        static::updated(function (Model $m) {
            $changes = collect($m->getChanges())->except(['updated_at']);
            if ($changes->isEmpty()) {
                return;
            }
            app(AuditLogger::class)->recordModel('updated', $m, [
                'old' => $changes->keys()->mapWithKeys(fn ($k) => [$k => $m->getOriginal($k)])->all(),
                'new' => $changes->all(),
            ]);
        });

        static::deleted(fn (Model $m) => app(AuditLogger::class)->recordModel('deleted', $m, ['old' => $m->getOriginal()]));
    }
}
