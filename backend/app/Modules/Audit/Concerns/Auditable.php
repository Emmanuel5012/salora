<?php

namespace App\Modules\Audit\Concerns;

use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Records created/updated/deleted events (with old and new values) into the audit chain.
 *
 * Models holding personal health information declare `auditClear()` - the attributes that are safe to
 * copy into the audit log. Every other attribute is recorded as '[phi]': the log proves THAT a field
 * changed (and who/when) without becoming a second, less protected copy of patient data.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (Model $m) => app(AuditLogger::class)->recordModel('created', $m, ['new' => $m->maskForAudit($m->getAttributes())]));

        static::updated(function (Model $m) {
            $changes = collect($m->getChanges())->except(['updated_at']);
            if ($changes->isEmpty()) {
                return;
            }
            app(AuditLogger::class)->recordModel('updated', $m, [
                'old' => $m->maskForAudit($changes->keys()->mapWithKeys(fn ($k) => [$k => $m->getOriginal($k)])->all()),
                'new' => $m->maskForAudit($changes->all()),
            ]);
        });

        static::deleted(fn (Model $m) => app(AuditLogger::class)->recordModel('deleted', $m, ['old' => $m->maskForAudit($m->getOriginal())]));
    }

    /** Return null (default) to log all values, or the list of attribute names that are safe to log. */
    protected function auditClear(): ?array
    {
        return null;
    }

    public function maskForAudit(array $values): array
    {
        $clear = $this->auditClear();
        if ($clear === null) {
            return $values;
        }
        $clear = array_merge($clear, ['id', 'organization_id', 'patient_id', 'facility_id', 'status', 'created_at', 'updated_at']);

        return collect($values)->map(fn ($v, $k) => in_array($k, $clear, true) ? $v : '[phi]')->all();
    }
}
