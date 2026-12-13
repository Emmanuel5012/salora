<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use App\Modules\Integration\Models\IntegrationWebhook;

/** How a connection leaves the system: never a secret, a secret hash, or an event payload. */
class ConnectionPresenter
{
    public function present(IntegrationConnection $c, bool $forPlatform = false): array
    {
        $open = IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->whereIn('status', ['pending', 'delivered', 'failed'])->count();
        $hook = IntegrationWebhook::query()->where('connection_id', $c->id)->first();

        return array_filter([
            'id' => $c->id, 'client_id' => $c->client_id, 'organization_id' => $forPlatform ? $c->organization_id : null, 'transport' => $c->transport, 'status' => $c->status, 'scopes' => $c->scopes,
            'mtls_required' => $c->mtls_required, 'suspended_reason' => $c->suspended_reason, 'software_version' => $c->software_version, 'queue_depth' => $c->queue_depth,
            'last_heartbeat_at' => $c->last_heartbeat_at?->toIso8601String(), 'last_success_at' => $c->last_success_at?->toIso8601String(), 'open_events' => $open,
            'open_conflicts' => \App\Modules\Integration\Models\IntegrationConflict::query()->where('connection_id', $c->id)->where('status', 'open')->count(),
            'webhook' => $hook ? ['url' => $hook->url, 'event_types' => $hook->event_types, 'status' => $hook->status, 'last_delivery_at' => $hook->last_delivery_at?->toIso8601String()] : null,
            'credentials' => $c->credentials()->orderBy('created_at')->get()->map(fn ($x) => ['key_id' => $x->key_id, 'kind' => $x->kind, 'status' => $x->status, 'last_used_at' => $x->last_used_at?->toIso8601String(), 'expires_at' => $x->expires_at?->toIso8601String()])->all(),
        ], fn ($v) => $v !== null);
    }

    /** Event metadata only: the payload (which can hold personal details) is never shown in the admin views. */
    public function event(IntegrationEvent $e): array
    {
        return ['id' => $e->id, 'event_id' => $e->event_id, 'type' => $e->type, 'sequence' => $e->sequence, 'status' => $e->status, 'attempts' => $e->attempts, 'last_error' => $e->last_error,
            'next_attempt_at' => $e->next_attempt_at?->toIso8601String(), 'occurred_at' => $e->occurred_at->toIso8601String(), 'acknowledged_at' => $e->acknowledged_at?->toIso8601String()];
    }
}
