<?php

namespace App\Http\Middleware\Integration;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every state-changing request carries an Idempotency-Key. The first outcome is stored for 7 days and returned again for a retry with the same
 * key and the same body (marked Idempotent-Replay); the same key with a different body is a 409. Server errors are not stored, so they can be retried.
 */
class IntegrationIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '') {
            throw new IntegrationException('idempotency_key_required', 'State-changing requests need an Idempotency-Key header.', 400);
        }
        if (! preg_match('/^[A-Za-z0-9_.:-]{8,80}$/', $key)) {
            throw new IntegrationException('validation_failed', 'The Idempotency-Key must be 8 to 80 letters, digits, - _ . or :.', 422);
        }
        /** @var IntegrationConnection $connection */
        $connection = $request->attributes->get('integration.connection');
        $hash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent());

        $row = DB::table('integration_idempotency_keys')->where('connection_id', $connection->id)->where('idempotency_key', $key)->where('expires_at', '>', now())->first();
        if ($row) {
            if (! hash_equals($row->request_hash, $hash)) {
                throw new IntegrationException('idempotency_conflict', 'This Idempotency-Key was already used with a different request.', 409);
            }

            return response($row->response_body, $row->response_status, ['Content-Type' => 'application/json', 'Idempotent-Replay' => 'true']);
        }
        DB::table('integration_idempotency_keys')->where('connection_id', $connection->id)->where('expires_at', '<=', now())->delete();

        $response = $next($request);
        if ($response->getStatusCode() < 500) {
            try {
                DB::table('integration_idempotency_keys')->insert(['id' => (string) Str::ulid(), 'connection_id' => $connection->id, 'idempotency_key' => $key, 'method' => $request->method(), 'path' => mb_substr($request->path(), 0, 200),
                    'request_hash' => $hash, 'response_status' => $response->getStatusCode(), 'response_body' => (string) $response->getContent(),
                    'expires_at' => now()->addDays((int) config('salora.integration.idempotency_ttl_days', 7)), 'created_at' => now(), 'updated_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent request with the same key stored its outcome first; this one's result is equivalent.
            }
        }

        return $response;
    }
}
