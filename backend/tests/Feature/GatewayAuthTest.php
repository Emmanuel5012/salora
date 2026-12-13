<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationCredential;
use App\Modules\Integration\Services\ConnectionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesConnections;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delivery phase 2, gateway authentication and request rules (test ids G1 to G8 in documentation/TESTING_STRATEGY.md). */
class GatewayAuthTest extends TestCase
{
    use MakesConnections, MakesTenants, RefreshDatabase;

    private $orgA;

    private $orgB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->orgA = $this->makeOrg('Org A', 'professional');
        $this->orgB = $this->makeOrg('Org B', 'professional');
    }

    // ---------------------------------------------------------------- G1: client credentials

    public function test_g1_a_correct_secret_gets_a_short_lived_bearer_token(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $res = $this->tokenResponse($c, $secret)->assertOk();
        $res->assertJsonPath('token_type', 'Bearer')->assertJsonPath('expires_in', 600);
        $this->assertStringContainsString('events:read', $res->json('scope'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertArrayNotHasKey('refresh_token', $res->json());
    }

    public function test_g1_unknown_client_and_wrong_secret_fail_the_same_way(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $wrong = $this->tokenResponse($c, 'scs_not-the-secret')->assertStatus(401);
        $unknown = $this->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => 'salora_nobody', 'client_secret' => $secret], ['Accept' => 'application/json'])->assertStatus(401);
        $missing = $this->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id], ['Accept' => 'application/json'])->assertStatus(401);
        foreach ([$wrong, $unknown, $missing] as $r) {
            $r->assertJsonPath('error.code', 'invalid_client');
        }
        $this->assertSame($wrong->json('error.message'), $unknown->json('error.message'), 'The message does not reveal whether the client exists.');
    }

    public function test_g1_only_the_client_credentials_grant_exists(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->post('/integration/v1/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonPath('error.code', 'invalid_request');
    }

    public function test_g1_a_suspended_connection_cannot_get_a_token_and_a_revoked_one_does_not_exist(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        app(ConnectionRegistry::class)->suspend($c, 'Under investigation');
        $this->tokenResponse($c, $secret)->assertStatus(403)->assertJsonPath('error.code', 'connection_suspended');
        app(ConnectionRegistry::class)->revoke($c->refresh());
        $this->tokenResponse($c, $secret)->assertStatus(401)->assertJsonPath('error.code', 'invalid_client');
    }

    public function test_g1_scope_can_be_narrowed_but_never_widened(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA, 'pull_connector', ['events:read', 'health:write']);
        $res = $this->tokenResponse($c, $secret, ['scope' => 'events:read'])->assertOk();
        $this->assertSame('events:read', $res->json('scope'));
        $this->tokenResponse($c, $secret, ['scope' => 'events:read profile:write'])->assertStatus(400)->assertJsonPath('error.code', 'invalid_scope');
    }

    public function test_g1_a_retired_credential_stops_working(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $next = app(ConnectionRegistry::class)->rotate($c);
        $oldKey = IntegrationCredential::query()->where('connection_id', $c->id)->where('status', 'active')->firstOrFail()->key_id;
        $this->tokenResponse($c, $secret)->assertOk();
        $this->tokenResponse($c, $next['client_secret'])->assertOk();         // both work during the overlap
        app(ConnectionRegistry::class)->retire($c, $oldKey);
        $this->tokenResponse($c, $secret)->assertStatus(401);
        $this->tokenResponse($c, $next['client_secret'])->assertOk();
        $this->assertSame('active', IntegrationCredential::query()->where('key_id', $next['key_id'])->firstOrFail()->status, 'The next credential took over.');
    }

    public function test_g1_the_last_valid_credential_cannot_be_retired(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $only = IntegrationCredential::query()->where('connection_id', $c->id)->firstOrFail();
        $this->expectExceptionMessage('only valid credential');
        app(ConnectionRegistry::class)->retire($c, $only->key_id);
    }

    public function test_g1_secrets_are_stored_only_as_hashes_and_webhook_secrets_encrypted(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA, 'push_webhook');
        $row = DB::table('integration_credentials')->where('connection_id', $c->id)->first();
        $this->assertNull($row->secret_encrypted);
        $this->assertNotSame($secret, $row->secret_hash);
        $this->assertSame(hash('sha256', $secret), $row->secret_hash);
        $this->assertStringNotContainsString($secret, json_encode(DB::table('integration_credentials')->get()));

        $r = app(ConnectionRegistry::class)->registerWebhook($c, 'https://hms.stmarys.com.ng/hooks', null);
        $raw = DB::table('integration_credentials')->where('connection_id', $c->id)->where('kind', 'webhook_secret')->value('secret_encrypted');
        $this->assertNotNull($r['signing_secret']);
        $this->assertStringNotContainsString($r['signing_secret'], (string) $raw, 'Stored encrypted.');
    }

    // ---------------------------------------------------------------- G2: tokens, scopes, immediacy

    public function test_g2_endpoints_need_a_valid_token(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->getJson('/integration/v1/connection')->assertStatus(401)->assertJsonPath('error.code', 'invalid_client');
        $this->getJson('/integration/v1/connection', ['Authorization' => 'Bearer nonsense'])->assertStatus(401);
        $token = $this->tokenFor($c, $secret);
        $this->asClient($token)->getJson('/integration/v1/connection')->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.transport', 'pull_connector');
        $tampered = substr($token, 0, -2).(substr($token, -2) === 'AA' ? 'BB' : 'AA');
        $this->asClient($tampered)->getJson('/integration/v1/connection')->assertStatus(401);
    }

    public function test_g2_a_token_expires_after_ten_minutes(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $token = $this->tokenFor($c, $secret);
        $this->travel(9)->minutes();
        $this->asClient($token)->getJson('/integration/v1/connection')->assertOk();
        $this->travel(2)->minutes();
        $this->asClient($token)->getJson('/integration/v1/connection')->assertStatus(401);
    }

    public function test_g2_suspending_a_connection_takes_effect_on_the_very_next_request(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $token = $this->tokenFor($c, $secret);
        $this->asClient($token)->getJson('/integration/v1/events')->assertOk();
        app(ConnectionRegistry::class)->suspend($c, 'Suspended by the platform');
        $this->asClient($token)->getJson('/integration/v1/events')->assertStatus(403)->assertJsonPath('error.code', 'connection_suspended');
        app(ConnectionRegistry::class)->reinstate($c->refresh());
        $this->asClient($token)->getJson('/integration/v1/events')->assertOk();
    }

    public function test_g2_retiring_the_credential_ends_its_tokens_at_once(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $next = app(ConnectionRegistry::class)->rotate($c);
        $token = $this->tokenFor($c, $secret);
        $oldKey = IntegrationCredential::query()->where('connection_id', $c->id)->where('status', 'active')->firstOrFail()->key_id;
        app(ConnectionRegistry::class)->retire($c, $oldKey);
        $this->asClient($token)->getJson('/integration/v1/connection')->assertStatus(401);
        $this->assertNotEmpty($next['key_id']);
    }

    public function test_g2_each_endpoint_needs_its_scope(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA, 'pull_connector', ['health:write']);
        $token = $this->tokenFor($c, $secret);
        $this->asClient($token)->getJson('/integration/v1/events')->assertStatus(403)->assertJsonPath('error.code', 'invalid_scope');
        $this->asClient($token, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => 'x', 'result' => 'received']]])->assertStatus(403);
        $this->asClient($token, $this->idem())->postJson('/integration/v1/heartbeat', ['queue_depth' => 0])->assertOk();
    }

    public function test_g2_reducing_scopes_applies_to_tokens_already_issued(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA, 'pull_connector', ['events:read', 'health:write']);
        $token = $this->tokenFor($c, $secret);
        $this->asClient($token)->getJson('/integration/v1/events')->assertOk();
        app(ConnectionRegistry::class)->setScopes($c, ['health:write']);
        $this->asClient($token)->getJson('/integration/v1/events')->assertStatus(403);
    }

    // ---------------------------------------------------------------- G3: private_key_jwt

    private function keypair(): array
    {
        $cfg = ['config' => base_path('tests/Support/openssl-test.cnf')];
        $key = openssl_pkey_new($cfg + ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key, (string) openssl_error_string());
        openssl_pkey_export($key, $private, null, $cfg);

        return [$private, openssl_pkey_get_details($key)['key']];
    }

    private function jwt(string $privatePem, array $claims, string $alg = 'RS256'): string
    {
        $b = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $signing = $b(json_encode(['alg' => $alg, 'typ' => 'JWT'])).'.'.$b(json_encode($claims));
        openssl_sign($signing, $sig, $privatePem, OPENSSL_ALGO_SHA256);

        return $signing.'.'.$b($sig);
    }

    private function assertionRequest($c, string $jwt)
    {
        return $this->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $jwt], ['Accept' => 'application/json']);
    }

    private function claims($c, array $override = []): array
    {
        return $override + ['iss' => $c->client_id, 'sub' => $c->client_id, 'aud' => url('/integration/v1/oauth/token'), 'exp' => time() + 120, 'jti' => bin2hex(random_bytes(8))];
    }

    public function test_g3_a_signed_assertion_gets_a_token_without_any_shared_secret(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        [$private, $public] = $this->keypair();
        app(ConnectionRegistry::class)->addPublicKey($c, $public);
        $res = $this->assertionRequest($c, $this->jwt($private, $this->claims($c)))->assertOk();
        $this->asClient($res->json('access_token'))->getJson('/integration/v1/connection')->assertOk();
    }

    public function test_g3_a_replayed_assertion_is_refused(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        [$private, $public] = $this->keypair();
        app(ConnectionRegistry::class)->addPublicKey($c, $public);
        $jwt = $this->jwt($private, $this->claims($c));
        $this->assertionRequest($c, $jwt)->assertOk();
        $this->assertionRequest($c, $jwt)->assertStatus(401)->assertJsonPath('error.code', 'replay_detected');
    }

    public function test_g3_bad_assertions_are_refused(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        [$private, $public] = $this->keypair();
        [$otherPrivate] = $this->keypair();
        app(ConnectionRegistry::class)->addPublicKey($c, $public);
        $cases = [
            'signed with another key' => $this->jwt($otherPrivate, $this->claims($c)),
            'expired' => $this->jwt($private, $this->claims($c, ['exp' => time() - 10])),
            'lives too long' => $this->jwt($private, $this->claims($c, ['exp' => time() + 3600])),
            'wrong audience' => $this->jwt($private, $this->claims($c, ['aud' => 'https://elsewhere.example/token'])),
            'wrong issuer' => $this->jwt($private, $this->claims($c, ['iss' => 'someone-else'])),
            'no jti' => $this->jwt($private, ['jti' => null] + $this->claims($c)),
            'alg none' => rtrim(strtr(base64_encode(json_encode(['alg' => 'none'])), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode(json_encode($this->claims($c))), '+/', '-_'), '=').'.',
            'alg hs256' => $this->jwt($private, $this->claims($c), 'HS256'),
        ];
        foreach ($cases as $why => $jwt) {
            $this->assertionRequest($c, $jwt)->assertStatus(401, $why);
        }
    }

    public function test_g3_weak_keys_are_not_accepted(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $cfg = ['config' => base_path('tests/Support/openssl-test.cnf')];
        $weak = openssl_pkey_new($cfg + ['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (! $weak) {
            $this->markTestSkipped('This OpenSSL refuses to create a 1024-bit key.');
        }
        $this->expectExceptionMessage('RSA public key of at least 2048 bits');
        app(ConnectionRegistry::class)->addPublicKey($c, openssl_pkey_get_details($weak)['key']);
    }

    // ---------------------------------------------------------------- G4: mutual TLS

    public function test_g4_mutual_tls_needs_a_matching_fingerprint_from_a_trusted_proxy(): void
    {
        $fp = str_repeat('ab', 32);
        [$c, $secret] = $this->makeConnection($this->orgA, 'pull_connector', null, true, $fp);
        $h = ['X-Client-Cert-Fingerprint' => $fp];

        // Not configured: the header is never believed, whoever sends it.
        $this->withHeaders($h)->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])
            ->assertStatus(403)->assertJsonPath('error.code', 'certificate_required');

        config(['salora.integration.mtls_trusted_proxies' => ['127.0.0.1']]);
        $this->withoutHeader('X-Client-Cert-Fingerprint');
        $this->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])->assertStatus(403);
        $this->withHeaders(['X-Client-Cert-Fingerprint' => str_repeat('cd', 32)])->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])->assertStatus(403);
        $res = $this->withHeaders($h)->post('/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])->assertOk();

        // The token alone is not enough on later requests either.
        $token = $res->json('access_token');
        $this->withoutHeader('X-Client-Cert-Fingerprint');
        $this->asClient($token)->getJson('/integration/v1/connection')->assertStatus(403);
        $this->asClient($token, $h)->getJson('/integration/v1/connection')->assertOk();
    }

    public function test_g4_a_fingerprint_is_required_when_mutual_tls_is_demanded(): void
    {
        $this->expectExceptionMessage('SHA-256');
        $this->makeConnection($this->orgA, 'pull_connector', null, true, 'not-a-fingerprint');
    }

    // ---------------------------------------------------------------- G5: tenancy

    public function test_g5_a_connection_is_bound_to_its_own_organization_and_events(): void
    {
        [$ca, $sa] = $this->makeConnection($this->orgA);
        [$cb, $sb] = $this->makeConnection($this->orgB);
        $outbox = app(\App\Modules\Integration\Services\EventOutbox::class);
        $ea = $outbox->publish($ca, 'platform.notice', ['message' => 'for A only', 'severity' => 'info']);
        $outbox->publish($cb, 'platform.notice', ['message' => 'for B only', 'severity' => 'info']);

        $b = $this->asClient($this->tokenFor($cb, $sb))->getJson('/integration/v1/events')->assertOk();
        $this->assertCount(1, $b->json('events'));
        $this->assertSame('for B only', $b->json('events.0.data.message'));
        $this->assertStringNotContainsString('for A only', $b->getContent());

        // B tries to acknowledge A's event: it is simply unknown to B, and A's event is untouched.
        $r = $this->asClient($this->tokenFor($cb, $sb), $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => $ea->event_id, 'result' => 'received']]])->assertOk();
        $this->assertSame('unknown', $r->json('results.0.outcome'));
        $this->assertSame('pending', $ea->refresh()->status);
    }

    public function test_g5_the_api_accepts_no_organization_identifier(): void
    {
        [$ca, $sa] = $this->makeConnection($this->orgA);
        $res = $this->asClient($this->tokenFor($ca, $sa), $this->idem())->postJson('/integration/v1/heartbeat', ['software_version' => '1.0.0', 'organization_id' => $this->orgB->id]);
        $res->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->asClient($this->tokenFor($ca, $sa))->getJson('/integration/v1/events?organization_id='.$this->orgB->id)->assertOk();     // ignored: still A's own
    }

    // ---------------------------------------------------------------- G6: idempotency

    public function test_g6_state_changing_requests_need_an_idempotency_key(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $t = $this->tokenFor($c, $secret);
        $this->asClient($t)->postJson('/integration/v1/heartbeat', ['queue_depth' => 1])->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->asClient($t, ['Idempotency-Key' => 'short'])->postJson('/integration/v1/heartbeat', ['queue_depth' => 1])->assertStatus(422);
    }

    public function test_g6_a_retry_with_the_same_key_returns_the_first_outcome_and_a_different_body_conflicts(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $t = $this->tokenFor($c, $secret);
        $key = ['Idempotency-Key' => 'retry-key-0001'];
        $first = $this->asClient($t, $key)->postJson('/integration/v1/heartbeat', ['queue_depth' => 3])->assertOk();
        $this->assertNull($first->headers->get('Idempotent-Replay'));
        $again = $this->asClient($t, $key)->postJson('/integration/v1/heartbeat', ['queue_depth' => 3])->assertOk();
        $this->assertSame('true', $again->headers->get('Idempotent-Replay'));
        $this->assertSame($first->json('server_time'), $again->json('server_time'), 'The stored outcome is returned, not recomputed.');
        $this->asClient($t, $key)->postJson('/integration/v1/heartbeat', ['queue_depth' => 9])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        $this->assertSame(3, $c->refresh()->queue_depth, 'The conflicting request changed nothing.');
    }

    public function test_g6_keys_are_per_connection_and_expire(): void
    {
        [$ca, $sa] = $this->makeConnection($this->orgA);
        [$cb, $sb] = $this->makeConnection($this->orgB);
        $key = ['Idempotency-Key' => 'shared-key-0001'];
        $this->asClient($this->tokenFor($ca, $sa), $key)->postJson('/integration/v1/heartbeat', ['queue_depth' => 1])->assertOk();
        $other = $this->asClient($this->tokenFor($cb, $sb), $key)->postJson('/integration/v1/heartbeat', ['queue_depth' => 2])->assertOk();
        $this->assertNull($other->headers->get('Idempotent-Replay'), "Another connection's key is its own.");
        $this->travel(8)->days();
        $again = $this->asClient($this->tokenFor($ca, $sa), $key)->postJson('/integration/v1/heartbeat', ['queue_depth' => 5])->assertOk();
        $this->assertNull($again->headers->get('Idempotent-Replay'), 'Expired after 7 days.');
    }

    // ---------------------------------------------------------------- G7: validation and limits

    public function test_g7_unknown_fields_are_refused_on_write_endpoints(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $t = $this->tokenFor($c, $secret);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/heartbeat', ['queue_depth' => 1, 'is_admin' => true])->assertStatus(422)->assertJsonPath('error.details.unknown.0', 'is_admin');
        $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => 'e', 'result' => 'maybe']]])->assertStatus(422);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [], 'extra' => 1])->assertStatus(422);
    }

    public function test_g7_an_oversized_body_is_refused(): void
    {
        config(['salora.integration.max_body_bytes' => 200]);
        [$c, $secret] = $this->makeConnection($this->orgA);
        $t = $this->tokenFor($c, $secret);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/heartbeat', ['software_version' => str_repeat('x', 500)])->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');
    }

    public function test_g7_https_is_required_when_configured(): void
    {
        config(['salora.integration.require_https' => true]);
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->post('http://localhost/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonPath('error.code', 'https_required');
        $token = $this->post('https://localhost/integration/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c->client_id, 'client_secret' => $secret], ['Accept' => 'application/json'])->assertOk()->json('access_token');
        $this->asClient($token)->getJson('http://localhost/integration/v1/connection')->assertStatus(400);
        $this->asClient($token)->getJson('https://localhost/integration/v1/connection')->assertOk();
    }

    // ---------------------------------------------------------------- G8: rate limits

    public function test_g8_a_connection_is_rate_limited_with_retry_after(): void
    {
        config(['salora.integration.rate_limit_per_minute' => 3]);
        [$c, $secret] = $this->makeConnection($this->orgA);
        [$other, $otherSecret] = $this->makeConnection($this->orgB);
        $t = $this->tokenFor($c, $secret);
        $ot = $this->tokenFor($other, $otherSecret);
        for ($i = 0; $i < 3; $i++) {
            $r = $this->asClient($t)->getJson('/integration/v1/connection')->assertOk();
            $this->assertSame('3', $r->headers->get('RateLimit-Limit'));
        }
        $blocked = $this->asClient($t)->getJson('/integration/v1/connection')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
        $this->assertNotNull($blocked->headers->get('Retry-After'));
        $this->asClient($ot)->getJson('/integration/v1/connection')->assertOk();          // one noisy client does not starve another
    }

    public function test_g8_the_token_endpoint_is_rate_limited(): void
    {
        config(['salora.integration.token_rate_limit_per_minute' => 3]);
        [$c] = $this->makeConnection($this->orgA);
        for ($i = 0; $i < 3; $i++) {
            $this->tokenResponse($c, 'scs_guess')->assertStatus(401);
        }
        $this->tokenResponse($c, 'scs_guess')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    }

    // ---------------------------------------------------------------- credentials via the API, audit

    public function test_the_connection_can_rotate_and_retire_its_own_credentials(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $t = $this->tokenFor($c, $secret);
        $new = $this->asClient($t, $this->idem())->postJson('/integration/v1/credentials/rotate')->assertCreated();
        $this->assertStringStartsWith('scs_', $new->json('client_secret'));
        $this->asClient($t, $this->idem())->postJson('/integration/v1/credentials/rotate')->assertStatus(409);                       // already one next
        $oldKey = IntegrationCredential::query()->where('connection_id', $c->id)->where('status', 'active')->firstOrFail()->key_id;
        $newToken = $this->tokenFor($c, $new->json('client_secret'));
        $this->asClient($newToken, $this->idem())->postJson("/integration/v1/credentials/{$oldKey}/retire")->assertOk()->assertJsonPath('status', 'retired');
        $this->tokenResponse($c, $secret)->assertStatus(401);
        $this->asClient($newToken, $this->idem())->postJson('/integration/v1/credentials/nope/retire')->assertStatus(404);
    }

    public function test_connection_changes_are_audited_without_secrets(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA, 'push_webhook');
        $r = app(ConnectionRegistry::class)->registerWebhook($c, 'https://hms.stmarys.com.ng/hooks', null);
        app(ConnectionRegistry::class)->suspend($c, 'Audit test reason');
        $rows = AuditLog::query()->withoutGlobalScopes()->where('entity_type', 'integration_connection')->where('entity_id', $c->id)->get();
        $actions = $rows->pluck('action')->all();
        foreach (['integration.connection_created', 'integration.webhook_registered', 'integration.connection_suspended'] as $a) {
            $this->assertContains($a, $actions);
        }
        $dump = json_encode($rows->toArray());
        $this->assertStringNotContainsString($secret, $dump);
        $this->assertStringNotContainsString((string) $r['signing_secret'], $dump);
    }
}
