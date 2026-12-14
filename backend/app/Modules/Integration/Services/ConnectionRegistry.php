<?php

namespace App\Modules\Integration\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationCredential;
use App\Modules\Integration\Models\IntegrationWebhook;
use App\Modules\Platform\Domains\DomainException;
use App\Modules\Platform\Domains\Hostname;
use App\Modules\Platform\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Creating, changing and ending connections and their credentials. Secrets are returned once, at creation, and never again: client secrets are
 * stored only as a hash, webhook secrets (which the hub must be able to sign with) encrypted. Every change is audited without the secrets.
 */
class ConnectionRegistry
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{connection: IntegrationConnection, client_secret: string} */
    public function create(Organization $org, string $transport, array $scopes, ?User $actor = null, ?string $environmentId = null, bool $mtls = false, ?string $fingerprint = null): array
    {
        if (! in_array($transport, IntegrationConnection::TRANSPORTS, true)) {
            throw new IntegrationException('validation_failed', 'Unknown transport.', 422);
        }
        $this->assertScopes($scopes);
        if ($mtls) {
            $this->requirePackage($org->id, 'advanced_auth', 'Client certificates (mTLS)');
        }
        if ($mtls && ! preg_match('/^[0-9a-f]{64}$/i', (string) $fingerprint)) {
            throw new IntegrationException('validation_failed', 'A client certificate fingerprint is the SHA-256 of the certificate, 64 hexadecimal characters.', 422);
        }
        if (IntegrationConnection::query()->where('organization_id', $org->id)->where('transport', $transport)->where('status', '<>', 'revoked')->exists()) {
            throw new IntegrationException('connection_exists', 'This organization already has a connection with that transport.', 409);
        }

        return DB::transaction(function () use ($org, $transport, $scopes, $actor, $environmentId, $mtls, $fingerprint) {
            $connection = IntegrationConnection::query()->create([
                'organization_id' => $org->id, 'environment_id' => $environmentId, 'client_id' => 'salora_'.bin2hex(random_bytes(10)), 'transport' => $transport,
                'status' => 'active', 'scopes' => array_values(array_unique($scopes)), 'mtls_required' => $mtls, 'client_cert_fingerprint' => $fingerprint ? strtolower($fingerprint) : null,
            ]);
            $secret = $this->newClientSecret($connection, 'active');
            $this->audited('integration.connection_created', $connection, $actor, ['transport' => $transport, 'scopes' => $connection->scopes]);

            return ['connection' => $connection, 'client_secret' => $secret];
        });
    }

    public function setScopes(IntegrationConnection $c, array $scopes, ?User $actor = null): IntegrationConnection
    {
        $this->assertScopes($scopes);
        $c->forceFill(['scopes' => array_values(array_unique($scopes))])->save();
        $this->audited('integration.scopes_changed', $c, $actor, ['scopes' => $c->scopes]);

        return $c;
    }

    public function suspend(IntegrationConnection $c, string $reason, ?User $actor = null): IntegrationConnection
    {
        if (in_array($c->status, ['revoked', 'suspended'], true)) {
            throw new IntegrationException('invalid_state', 'This connection is already '.$c->status.'.', 409);
        }
        $c->forceFill(['status' => 'suspended', 'suspended_reason' => mb_substr($reason, 0, 300)])->save();
        $this->audited('integration.connection_suspended', $c, $actor, ['reason' => $c->suspended_reason]);

        return $c;
    }

    public function reinstate(IntegrationConnection $c, ?User $actor = null): IntegrationConnection
    {
        if ($c->status !== 'suspended') {
            throw new IntegrationException('invalid_state', 'Only a suspended connection can be reinstated.', 409);
        }
        $c->forceFill(['status' => 'active', 'suspended_reason' => null, 'last_heartbeat_at' => null])->save();
        $this->audited('integration.connection_reinstated', $c, $actor, []);

        return $c;
    }

    /** Permanent: every credential is retired and the connection can never authenticate again. */
    public function revoke(IntegrationConnection $c, ?User $actor = null): IntegrationConnection
    {
        DB::transaction(function () use ($c) {
            $c->forceFill(['status' => 'revoked'])->save();
            IntegrationCredential::query()->where('connection_id', $c->id)->where('status', '<>', 'retired')->update(['status' => 'retired']);
        });
        $this->audited('integration.connection_revoked', $c, $actor, []);

        return $c;
    }

    /** The `next` client secret, shown once. The client switches to it, then the old one is retired. */
    public function rotate(IntegrationConnection $c, ?User $actor = null): array
    {
        if (IntegrationCredential::query()->where('connection_id', $c->id)->where('kind', 'client_secret')->where('status', 'next')->exists()) {
            throw new IntegrationException('rotation_in_progress', 'A new secret already exists. Retire the old one first, or retire the new one.', 409);
        }
        $secret = $this->newClientSecret($c, 'next');
        $next = IntegrationCredential::query()->where('connection_id', $c->id)->where('kind', 'client_secret')->where('status', 'next')->firstOrFail();
        $this->audited('integration.credential_rotated', $c, $actor, ['key_id' => $next->key_id]);

        return ['key_id' => $next->key_id, 'client_secret' => $secret];
    }

    /** Retires a credential. The last valid credential of a kind cannot be retired: that would lock the connection out. */
    public function retire(IntegrationConnection $c, string $keyId, ?User $actor = null): IntegrationCredential
    {
        $cred = IntegrationCredential::query()->where('connection_id', $c->id)->where('key_id', $keyId)->first();
        if (! $cred) {
            throw new IntegrationException('unknown_credential', 'No such credential on this connection.', 404);
        }
        if ($cred->status === 'retired') {
            return $cred;
        }
        $others = IntegrationCredential::query()->where('connection_id', $c->id)->where('kind', $cred->kind)->where('id', '<>', $cred->id)->whereIn('status', ['active', 'next'])->get()->filter->isValid();
        if ($others->isEmpty()) {
            throw new IntegrationException('last_credential', 'This is the only valid credential; create a new one first.', 409);
        }
        DB::transaction(function () use ($cred, $others) {
            $wasActive = $cred->status === 'active';
            $cred->forceFill(['status' => 'retired', 'rotated_at' => now()])->save();
            if ($wasActive && ! $others->contains('status', 'active')) {
                $others->first()->forceFill(['status' => 'active'])->save();          // the next credential takes over
            }
        });
        $this->audited('integration.credential_retired', $c, $actor, ['key_id' => $keyId]);

        return $cred->refresh();
    }

    /** Registers an RSA public key so the client can authenticate with a signed assertion instead of a shared secret. */
    public function addPublicKey(IntegrationConnection $c, string $pem, ?User $actor = null): IntegrationCredential
    {
        $this->requirePackage($c->organization_id, 'advanced_auth', 'Signed-assertion (private key) authentication');
        $key = @openssl_pkey_get_public($pem);
        $details = $key ? openssl_pkey_get_details($key) : null;
        if (! $details || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < 2048) {
            throw new IntegrationException('validation_failed', 'Provide an RSA public key of at least 2048 bits in PEM form.', 422);
        }
        $cred = IntegrationCredential::query()->create(['connection_id' => $c->id, 'kind' => 'public_key', 'key_id' => 'key_'.bin2hex(random_bytes(8)), 'secret_encrypted' => $pem, 'status' => 'active']);
        $this->audited('integration.public_key_added', $c, $actor, ['key_id' => $cred->key_id]);

        return $cred;
    }

    /**
     * Registers or changes the push endpoint. Returns the signing secret ONCE, only when a new one was created. The URL must be https, on a
     * public hostname (no IP address, no internal name) and on the standard port, so the hub cannot be aimed at internal services.
     *
     * @return array{webhook: IntegrationWebhook, signing_secret: ?string}
     */
    public function registerWebhook(IntegrationConnection $c, string $url, ?array $eventTypes, ?User $actor = null): array
    {
        $this->requirePackage($c->organization_id, 'webhooks', 'Webhook delivery');
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new IntegrationException('validation_failed', 'The webhook address must be an https URL on the standard port.', 422);
        }
        try {
            $parts['host'] = Hostname::normalize($parts['host']);
        } catch (DomainException) {
            throw new IntegrationException('validation_failed', 'The webhook address must use a public hostname.', 422);
        }
        if ($eventTypes !== null && array_diff($eventTypes, EventTypes::names())) {
            throw new IntegrationException('validation_failed', 'Unknown event type in the subscription.', 422);
        }
        $clean = 'https://'.$parts['host'].($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return DB::transaction(function () use ($c, $clean, $eventTypes, $actor) {
            $webhook = IntegrationWebhook::query()->updateOrCreate(['connection_id' => $c->id], ['url' => $clean, 'event_types' => $eventTypes, 'status' => 'active']);
            $secret = null;
            if (! IntegrationCredential::query()->where('connection_id', $c->id)->where('kind', 'webhook_secret')->whereIn('status', ['active', 'next'])->exists()) {
                $secret = 'whsec_'.$this->random(32);
                IntegrationCredential::query()->create(['connection_id' => $c->id, 'kind' => 'webhook_secret', 'key_id' => 'key_'.bin2hex(random_bytes(8)), 'secret_encrypted' => $secret, 'status' => 'active']);
            }
            $this->audited('integration.webhook_registered', $c, $actor, ['host' => parse_url($clean, PHP_URL_HOST), 'event_types' => $eventTypes]);

            return ['webhook' => $webhook, 'signing_secret' => $secret];
        });
    }

    /** Adds a second signing secret (the receiver accepts either during the overlap). Returned once. */
    public function rotateWebhookSecret(IntegrationConnection $c, ?User $actor = null): string
    {
        if (IntegrationCredential::query()->where('connection_id', $c->id)->where('kind', 'webhook_secret')->where('status', 'next')->exists()) {
            throw new IntegrationException('rotation_in_progress', 'A new signing secret already exists. Retire the old one first.', 409);
        }
        $secret = 'whsec_'.$this->random(32);
        $cred = IntegrationCredential::query()->create(['connection_id' => $c->id, 'kind' => 'webhook_secret', 'key_id' => 'key_'.bin2hex(random_bytes(8)), 'secret_encrypted' => $secret, 'status' => 'next']);
        $this->audited('integration.webhook_secret_rotated', $c, $actor, ['key_id' => $cred->key_id]);

        return $secret;
    }

    /** @return array<int, string> every signing secret currently valid (during rotation, two) */
    public function signingSecrets(IntegrationConnection $c): array
    {
        return IntegrationCredential::query()->where('connection_id', $c->id)->where('kind', 'webhook_secret')->whereIn('status', ['active', 'next'])->get()
            ->filter->isValid()->map(fn ($x) => (string) $x->secret_encrypted)->values()->all();
    }

    private function newClientSecret(IntegrationConnection $c, string $status): string
    {
        $secret = 'scs_'.$this->random(32);
        IntegrationCredential::query()->create(['connection_id' => $c->id, 'kind' => 'client_secret', 'key_id' => 'key_'.bin2hex(random_bytes(8)), 'secret_hash' => hash('sha256', $secret), 'status' => $status]);

        return $secret;
    }

    private function assertScopes(array $scopes): void
    {
        if ($scopes === [] || array_diff($scopes, IntegrationConnection::SCOPES)) {
            throw new IntegrationException('invalid_scope', 'Grant at least one known scope.', 422, ['known' => IntegrationConnection::SCOPES]);
        }
    }

    private function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function audited(string $action, IntegrationConnection $c, ?User $actor, array $changes): void
    {
        $this->audit->record($action, ['organization_id' => $c->organization_id, 'actor_user_id' => $actor?->id, 'entity_type' => 'integration_connection', 'entity_id' => $c->id, 'changes' => $changes]);
    }

    /** A package decides what a connection may use; the refusal keeps the integration error envelope. */
    private function requirePackage(string $organizationId, string $key, string $what): void
    {
        if (! app(\App\Modules\Platform\Services\Entitlements::class)->allows($organizationId, $key)) {
            throw new IntegrationException('not_in_package', "{$what} is not part of this organization's package.", 403);
        }
    }
}
