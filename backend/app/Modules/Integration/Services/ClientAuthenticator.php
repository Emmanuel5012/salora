<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Authenticates a client at the token endpoint: client secret, or a signed JWT assertion (private_key_jwt, RFC 7523), then mutual TLS if required. */
class ClientAuthenticator
{
    public const ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';

    public function __construct(private readonly TokenService $tokens) {}

    /** @return array{token: string, expires_in: int, scope: string} */
    public function issueToken(Request $request): array
    {
        if ($request->input('grant_type') !== 'client_credentials') {
            throw new IntegrationException('invalid_request', 'Only the client_credentials grant is supported.', 400);
        }
        $clientId = (string) $request->input('client_id', '');
        $connection = $clientId !== '' ? IntegrationConnection::query()->where('client_id', $clientId)->first() : null;
        if (! $connection || $connection->status === 'revoked') {
            $this->burn($request);                                   // spend comparable time; unknown and wrong-secret look the same
            throw new IntegrationException('invalid_client', 'Client authentication failed.', 401);
        }
        $credential = $request->filled('client_assertion') ? $this->checkAssertion($request, $connection) : $this->checkSecret($request, $connection);
        if (! $credential) {
            throw new IntegrationException('invalid_client', 'Client authentication failed.', 401);
        }
        if (! $connection->isUsable()) {
            throw new IntegrationException('connection_suspended', $connection->status === 'pending' ? 'This connection has not been approved yet.' : 'This connection is suspended.', 403);
        }
        $this->checkCertificate($request, $connection);

        $granted = $connection->scopes ?? [];
        $requested = array_values(array_filter(explode(' ', trim((string) $request->input('scope', '')))));
        if ($requested !== [] && array_diff($requested, $granted)) {
            throw new IntegrationException('invalid_scope', 'A requested scope is not granted to this connection.', 400);
        }
        $scopes = $requested ?: $granted;
        $credential->forceFill(['last_used_at' => now()])->save();
        $issued = $this->tokens->issue($connection, $credential, $scopes);

        return ['token' => $issued['token'], 'expires_in' => $issued['expires_in'], 'scope' => implode(' ', $scopes)];
    }

    /** Mutual TLS: the fingerprint is believed only from a configured proxy (the direct peer), never from an arbitrary client. */
    public function checkCertificate(Request $request, IntegrationConnection $connection): void
    {
        if (! $connection->mtls_required) {
            return;
        }
        $peer = (string) $request->server->get('REMOTE_ADDR');
        $trusted = in_array($peer, (array) config('salora.integration.mtls_trusted_proxies', []), true);
        $presented = strtolower((string) $request->header((string) config('salora.integration.mtls_header', 'X-Client-Cert-Fingerprint')));
        $registered = strtolower((string) $connection->client_cert_fingerprint);
        if (! $trusted || $presented === '' || $registered === '' || ! hash_equals($registered, $presented)) {
            throw new IntegrationException('certificate_required', 'This connection requires a registered client certificate.', 403);
        }
    }

    private function checkSecret(Request $request, IntegrationConnection $connection): ?IntegrationCredential
    {
        $secret = (string) $request->input('client_secret', '');
        $hash = hash('sha256', $secret);
        $matched = null;
        foreach (IntegrationCredential::query()->where('connection_id', $connection->id)->where('kind', 'client_secret')->get() as $credential) {
            if ($secret !== '' && $credential->isValid() && hash_equals((string) $credential->secret_hash, $hash)) {
                $matched = $credential;
            }
        }

        return $matched;
    }

    private function checkAssertion(Request $request, IntegrationConnection $connection): ?IntegrationCredential
    {
        if ($request->input('client_assertion_type') !== self::ASSERTION_TYPE) {
            return null;
        }
        $parts = explode('.', (string) $request->input('client_assertion'));
        if (count($parts) !== 3) {
            return null;
        }
        $header = json_decode((string) $this->unb64($parts[0]), true);
        $claims = json_decode((string) $this->unb64($parts[1]), true);
        $signature = $this->unb64($parts[2]);
        // Only RS256 is accepted: never "none", never a symmetric algorithm chosen by the sender.
        if (! is_array($header) || ($header['alg'] ?? '') !== 'RS256' || ! is_array($claims) || $signature === false) {
            return null;
        }
        $now = now()->timestamp;
        $ok = ($claims['iss'] ?? null) === $connection->client_id && ($claims['sub'] ?? null) === $connection->client_id
            && ($claims['aud'] ?? null) === $request->url() && is_int($claims['exp'] ?? null) && $claims['exp'] > $now && $claims['exp'] <= $now + 300 && ! empty($claims['jti']) && is_string($claims['jti']);
        if (! $ok) {
            return null;
        }
        $matched = null;
        foreach (IntegrationCredential::query()->where('connection_id', $connection->id)->where('kind', 'public_key')->get() as $credential) {
            if ($credential->isValid() && openssl_verify($parts[0].'.'.$parts[1], $signature, (string) $credential->secret_encrypted, OPENSSL_ALGO_SHA256) === 1) {
                $matched = $credential;
            }
        }
        // A given assertion works once: its jti is remembered until it would have expired anyway.
        if ($matched && ! Cache::add('integration.jti.'.hash('sha256', $connection->id.'|'.$claims['jti']), 1, max(1, $claims['exp'] - $now))) {
            throw new IntegrationException('replay_detected', 'This assertion has already been used.', 401);
        }

        return $matched;
    }

    private function burn(Request $request): void
    {
        hash_equals(hash('sha256', 'x'), hash('sha256', (string) $request->input('client_secret', '')));
    }

    private function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
