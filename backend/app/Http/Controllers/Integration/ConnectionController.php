<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Modules\Integration\Services\HealthMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The connection's own view of itself: status, heartbeat, credential rotation. Always the connection in the token, never one named in the request. */
class ConnectionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $c = $this->connection($request);

        return response()->json(['data' => ['status' => $c->status, 'transport' => $c->transport, 'scopes' => $c->scopes, 'mtls_required' => $c->mtls_required,
            'minimum_supported_version' => config('salora.integration.minimum_supported_version', '1.0.0')]]);
    }

    public function heartbeat(Request $request, HealthMonitor $monitor): JsonResponse
    {
        $this->strict($request, ['software_version', 'schema_versions', 'queue_depth', 'sent_at']);
        $data = $request->validate(['software_version' => ['nullable', 'string', 'max:40'], 'schema_versions' => ['nullable', 'array'], 'schema_versions.*' => ['integer', 'min:1'],
            'queue_depth' => ['nullable', 'integer', 'min:0'], 'sent_at' => ['nullable', 'date']]);
        $c = $this->connection($request);
        $monitor->heartbeat($c, $data['software_version'] ?? null, $data['queue_depth'] ?? null);
        $c->refresh();

        return response()->json(['status' => $c->status, 'server_time' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'minimum_supported_version' => config('salora.integration.minimum_supported_version', '1.0.0'),
            'pending_events' => IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->whereIn('status', ['pending', 'delivered', 'failed'])->count(), 'deprecations' => []]);
    }

    public function rotate(Request $request, ConnectionRegistry $registry): JsonResponse
    {
        $result = $registry->rotate($this->connection($request));

        return response()->json(['key_id' => $result['key_id'], 'client_secret' => $result['client_secret'], 'note' => 'Shown once. Switch the client to it, then retire the old credential.'], 201);
    }

    public function retire(Request $request, string $keyId, ConnectionRegistry $registry): JsonResponse
    {
        $cred = $registry->retire($this->connection($request), $keyId);

        return response()->json(['key_id' => $cred->key_id, 'status' => $cred->status]);
    }

    private function connection(Request $request): IntegrationConnection
    {
        return $request->attributes->get('integration.connection');
    }

    /** Unknown fields on a write endpoint are refused (INTEGRATION_API.md section 7). */
    private function strict(Request $request, array $allowed): void
    {
        $extra = array_values(array_diff(array_keys($request->json()->all()), $allowed));
        if ($extra) {
            throw new IntegrationException('validation_failed', 'Unknown field(s) in the request.', 422, ['unknown' => $extra]);
        }
    }
}
