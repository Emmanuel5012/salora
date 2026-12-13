<?php

namespace App\Modules\Integration\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Integration\Models\IntegrationConnection;

/**
 * Heartbeat-based status: no heartbeat for 5 minutes is 'degraded', for 15 minutes 'offline'; a heartbeat brings it back to 'active'.
 * In-process connections have no heartbeat (the hospital is inside the hub) and are never degraded by silence. Suspended, pending and revoked
 * connections are left alone.
 */
class HealthMonitor
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return int how many connections changed status */
    public function sweep(): int
    {
        $changed = 0;
        $degraded = (int) config('salora.integration.heartbeat_degraded_minutes', 5);
        $offline = (int) config('salora.integration.heartbeat_offline_minutes', 15);
        foreach (IntegrationConnection::query()->whereIn('status', ['active', 'degraded', 'offline'])->where('transport', '<>', 'in_process')->get() as $c) {
            $age = ($c->last_heartbeat_at ?? $c->created_at)->diffInMinutes(now(), true);
            $status = $age >= $offline ? 'offline' : ($age >= $degraded ? 'degraded' : 'active');
            if ($status !== $c->status) {
                $from = $c->status;
                $c->forceFill(['status' => $status])->save();
                $this->audit->record('integration.status_changed', ['organization_id' => $c->organization_id, 'actor_user_id' => null, 'entity_type' => 'integration_connection', 'entity_id' => $c->id, 'changes' => ['from' => $from, 'to' => $status]]);
                $changed++;
            }
        }

        return $changed;
    }

    public function heartbeat(IntegrationConnection $c, ?string $version, ?int $queueDepth): void
    {
        $from = $c->status;
        $c->forceFill(['last_heartbeat_at' => now(), 'software_version' => $version ? mb_substr($version, 0, 40) : $c->software_version, 'queue_depth' => $queueDepth,
            'status' => in_array($from, ['degraded', 'offline'], true) ? 'active' : $from])->save();
        if ($from !== $c->status) {
            $this->audit->record('integration.status_changed', ['organization_id' => $c->organization_id, 'actor_user_id' => null, 'entity_type' => 'integration_connection', 'entity_id' => $c->id, 'changes' => ['from' => $from, 'to' => $c->status]]);
        }
    }
}
