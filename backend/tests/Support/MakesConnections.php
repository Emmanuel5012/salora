<?php

namespace Tests\Support;

use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Modules\Platform\Models\Organization;

/** Helpers for tests of the integration gateway. */
trait MakesConnections
{
    protected const ALL_HOSPITAL_SCOPES = ['profile:write', 'catalogue:write', 'availability:write', 'events:read', 'bookings:read', 'bookings:write', 'health:write', 'credentials:rotate'];

    /** @return array{0: IntegrationConnection, 1: string} the connection and its client secret (shown once, as in real life) */
    protected function makeConnection(Organization $org, string $transport = 'pull_connector', ?array $scopes = null, bool $mtls = false, ?string $fingerprint = null): array
    {
        $r = app(ConnectionRegistry::class)->create($org, $transport, $scopes ?? self::ALL_HOSPITAL_SCOPES, null, null, $mtls, $fingerprint);

        return [$r['connection'], $r['client_secret']];
    }

    /** Asks the token endpoint for a token and returns the response. */
    protected function tokenResponse(IntegrationConnection $c, string $secret, array $extra = [])
    {
        return $this->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret] + $extra, ['Accept' => 'application/json']);
    }

    protected function tokenFor(IntegrationConnection $c, string $secret, array $extra = []): string
    {
        $res = $this->tokenResponse($c, $secret, $extra);
        $res->assertOk();

        return $res->json('access_token');
    }

    protected function asClient(string $token, array $headers = []): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'] + $headers);
    }

    private int $keyCounter = 0;

    protected function idem(): array
    {
        return ['Idempotency-Key' => 'test-key-'.(++$this->keyCounter).'-'.bin2hex(random_bytes(4))];
    }
}
