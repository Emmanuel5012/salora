<?php

namespace App\Modules\Integration\Connector;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * The hospital deployment's side of /integration/v1. It only ever calls OUT: nothing in the hospital needs to accept a connection from the
 * hub. It authenticates with its client credentials, keeps the short-lived token until just before it expires, and asks for a new one on 401.
 */
class ConnectorClient
{
    private ?string $token = null;

    private int $tokenExpires = 0;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly bool $allowInsecure = false,
        private readonly int $timeout = 15,
    ) {
        if (! $allowInsecure && ! str_starts_with($baseUrl, 'https://')) {
            throw new ConnectorException('https_required', 'The central platform address must be https.');
        }
    }

    public static function fromConfig(): static
    {
        $c = config('salora.connector');
        $class = $c['client_class'] ?: static::class;

        return new $class((string) $c['central_url'], (string) $c['client_id'], (string) $c['client_secret'], (bool) $c['allow_insecure_http']);
    }

    public function connection(): array
    {
        return $this->call('GET', 'connection')['data'];
    }

    public function heartbeat(?string $version, int $queueDepth): array
    {
        return $this->call('POST', 'heartbeat', ['software_version' => $version, 'queue_depth' => $queueDepth], 'hb-'.bin2hex(random_bytes(8)));
    }

    /** @return array{events: array<int, array>, next_cursor: int, has_more: bool} */
    public function events(?int $cursor, int $limit = 50): array
    {
        return $this->call('GET', 'events', null, null, array_filter(['cursor' => $cursor, 'limit' => $limit], fn ($v) => $v !== null));
    }

    /** @param array<int, array{event_id: string, result: string, error_code?: string}> $acks */
    public function ack(array $acks): array
    {
        return $this->call('POST', 'events/ack', ['acks' => $acks], 'ack-'.hash('sha256', json_encode($acks)));
    }

    public function decide(string $bookingId, array $body, string $idempotencyKey): array
    {
        return $this->call('POST', "bookings/$bookingId/decision", $body, $idempotencyKey)['data'];
    }

    public function bookingStatus(string $bookingId, array $body, string $idempotencyKey): array
    {
        return $this->call('POST', "bookings/$bookingId/status", $body, $idempotencyKey)['data'];
    }

    public function putProfile(string $externalId, array $body): array
    {
        return $this->call('PUT', "provider/profiles/$externalId", $body, 'profile-'.$externalId.'-v'.($body['version'] ?? 0));
    }

    public function putItem(string $kind, string $externalId, array $body): array
    {
        return $this->call('PUT', "provider/items/$kind/$externalId", $body, 'item-'.$kind.'-'.$externalId.'-v'.($body['version'] ?? 0));
    }

    public function putAvailability(array $body): array
    {
        return $this->call('PUT', 'provider/availability', $body, 'avail-'.bin2hex(random_bytes(8)));
    }

    // ---------------------------------------------------------------- transport

    /** @return array<string, mixed> */
    private function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null, array $query = [], bool $retried = false): array
    {
        $this->ensureToken();
        $req = $this->http();
        $idempotencyKey && $req = $req->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        try {
            $url = rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
            $res = match ($method) {
                'GET' => $req->get($url, $query),
                'POST' => $req->post($url, $body ?? []),
                'PUT' => $req->put($url, $body ?? []),
                default => throw new ConnectorException('bad_method', 'Unsupported method.'),
            };
        } catch (ConnectionException $e) {
            throw new ConnectorException('unreachable', 'The central platform could not be reached.');
        }
        if ($res->status() === 401 && ! $retried) {
            $this->token = null;                                   // expired or retired: authenticate again once

            return $this->call($method, $path, $body, $idempotencyKey, $query, true);
        }
        if ($res->failed()) {
            $err = $res->json('error') ?? [];
            throw new ConnectorException((string) ($err['code'] ?? 'http_'.$res->status()), (string) ($err['message'] ?? 'The request failed.'), $res->status(), (array) ($err['details'] ?? []));
        }

        return (array) $res->json();
    }

    private function ensureToken(): void
    {
        if ($this->token && time() < $this->tokenExpires - 30) {
            return;
        }
        try {
            $res = Http::asForm()->acceptJson()->timeout($this->timeout)->withOptions(['allow_redirects' => false])->post(rtrim($this->baseUrl, '/').'/oauth/token',
                ['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret]);
        } catch (ConnectionException) {
            throw new ConnectorException('unreachable', 'The central platform could not be reached.');
        }
        if ($res->failed()) {
            $err = $res->json('error') ?? [];
            throw new ConnectorException((string) ($err['code'] ?? 'http_'.$res->status()), (string) ($err['message'] ?? 'Authentication failed.'), $res->status());
        }
        $this->token = (string) $res->json('access_token');
        $this->tokenExpires = time() + (int) $res->json('expires_in', 600);
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) $this->token)->acceptJson()->timeout($this->timeout)->withOptions(['allow_redirects' => false]);
    }
}
