<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationCredential;

/**
 * Short-lived bearer tokens: stateless and signed with a key derived from APP_KEY, never stored. Every request re-reads the connection and the
 * credential, so suspending a connection or retiring a credential takes effect on the very next request, not when the token expires.
 * Format: "sit1.<base64url json {c: connection id, k: credential key id, s: scopes, e: expiry}>.<base64url hmac>".
 */
class TokenService
{
    public function issue(IntegrationConnection $connection, IntegrationCredential $credential, array $scopes): array
    {
        $ttl = (int) config('salora.integration.token_ttl_seconds', 600);
        $body = $this->b64(json_encode(['c' => $connection->id, 'k' => $credential->key_id, 's' => array_values($scopes), 'e' => now()->timestamp + $ttl, 'j' => bin2hex(random_bytes(6))]));

        return ['token' => 'sit1.'.$body.'.'.$this->b64($this->mac($body)), 'expires_in' => $ttl];
    }

    /**
     * @return array{connection: IntegrationConnection, credential: IntegrationCredential, scopes: array<int, string>}
     */
    public function verify(string $token): array
    {
        $fail = fn () => new IntegrationException('invalid_client', 'The access token is missing, invalid or expired.', 401);
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'sit1') {
            throw $fail();
        }
        if (! hash_equals($this->mac($parts[1]), (string) $this->unb64($parts[2]))) {
            throw $fail();
        }
        $claims = json_decode((string) $this->unb64($parts[1]), true);
        if (! is_array($claims) || ($claims['e'] ?? 0) < now()->timestamp) {
            throw $fail();
        }
        $connection = IntegrationConnection::query()->find($claims['c'] ?? '');
        $credential = $connection ? IntegrationCredential::query()->where('connection_id', $connection->id)->where('key_id', $claims['k'] ?? '')->first() : null;
        if (! $connection || ! $credential || ! $credential->isValid() || $connection->status === 'revoked') {
            throw $fail();
        }
        if (! $connection->isUsable()) {
            throw new IntegrationException('connection_suspended', 'This connection is not active.', 403);
        }

        // A token can carry only scopes the connection still holds (scopes can be reduced after a token was issued).
        return ['connection' => $connection, 'credential' => $credential, 'scopes' => array_values(array_intersect($claims['s'] ?? [], $connection->scopes ?? []))];
    }

    private function mac(string $body): string
    {
        $key = hash_hkdf('sha256', (string) config('app.key'), 32, 'salora-integration-token');

        return hash_hmac('sha256', $body, $key, true);
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
