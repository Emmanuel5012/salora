<?php

namespace App\Modules\Platform\Domains;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\TenantDomain;
use App\Support\Deployment\Roles;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The life of a customer domain (documentation/DEPLOYMENT_ARCHITECTURE.md section 5).
 *
 *   pending_verification -> ownership_verified -> certificate_pending -> active -> suspended / removed
 *
 * The only way to 'active' is through both proofs (the TXT record for ownership, the CNAME or address for routing) and then a certificate
 * check that finds a serving certificate. Nothing in this class, and no endpoint, sets 'active' any other way.
 */
class DomainRegistry
{
    public function __construct(
        private readonly DnsResolver $dns,
        private readonly CertificateChecker $certificates,
        private readonly HostDirectory $directory,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- registering

    public function register(Organization $org, string $rawHostname, string $purpose, ?string $facilityId, ?User $actor = null, ?string $certificateMode = null): TenantDomain
    {
        if (! in_array($purpose, TenantDomain::PURPOSES, true)) {
            throw new DomainException('invalid_purpose', 'Choose what the domain is for: the staff portal, the patient portal, appointments or the public profile.');
        }
        $mode = $certificateMode ?? (Roles::model() === 'shared_saas' ? 'managed' : 'manual');
        if (! in_array($mode, ['managed', 'manual'], true)) {
            throw new DomainException('invalid_certificate_mode', 'The certificate is either managed for you or installed by you.');
        }
        if ($mode === 'managed' && Roles::model() === 'on_premises') {
            throw new DomainException('invalid_certificate_mode', 'On your own servers you install and renew the certificate yourself.');
        }
        $hostname = Hostname::normalize($rawHostname);
        if ($facilityId !== null && ! DB::table('facilities')->where('organization_id', $org->id)->where('id', $facilityId)->exists()) {
            throw new DomainException('facility_invalid', 'That facility does not belong to this organization.');
        }

        try {
            return DB::transaction(function () use ($org, $hostname, $purpose, $facilityId, $actor, $mode) {
                $count = TenantDomain::query()->where('organization_id', $org->id)->where('status', '<>', 'removed')->count();
                $existing = TenantDomain::query()->where('hostname', $hostname)->lockForUpdate()->first();
                if ($existing && $existing->organization_id !== $org->id) {
                    // Do not say who has it: that is not for anyone else to learn.
                    throw new DomainException('hostname_unavailable', 'That hostname cannot be registered. If it is yours, contact support.', 409);
                }
                if ($existing && $existing->status !== 'removed') {
                    throw new DomainException('already_registered', 'That hostname is already registered for your organization.', 409);
                }
                app(\App\Modules\Platform\Services\Entitlements::class)->requireRoom($org, 'max_domains', $count, 'custom domains');
                if ($count >= (int) config('salora.domains.max_per_organization', 10)) {
                    throw new DomainException('domain_limit', 'This organization has reached its limit of domains.', 422);
                }
                $fields = [
                    'organization_id' => $org->id, 'facility_id' => $facilityId, 'environment_id' => $this->environmentFor($org), 'hostname' => $hostname, 'purpose' => $purpose, 'primary_slot' => null,
                    'status' => 'pending_verification', 'verification_token' => bin2hex(random_bytes(24)), 'certificate_mode' => $mode, 'certificate_status' => 'unknown',
                    'verification_expires_at' => now()->addDays((int) config('salora.domains.verification_ttl_days', 7)),
                    'ownership_verified_at' => null, 'routing_verified_at' => null, 'certificate_expires_at' => null, 'certificate_issuer' => null, 'certificate_checked_at' => null,
                    'activated_at' => null, 'suspended_at' => null, 'suspended_reason' => null, 'failed_reason' => null, 'removed_at' => null, 'released_after' => null, 'created_by' => $actor?->id,
                ];
                if ($existing) {
                    $existing->forceFill($fields)->save();                    // the same organization taking back a hostname it removed
                    $domain = $existing;
                } else {
                    $domain = TenantDomain::query()->create($fields);
                }
                $this->audited('domain.registered', $domain, $actor, ['hostname' => $hostname, 'purpose' => $purpose]);

                return $domain->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('hostname_unavailable', 'That hostname cannot be registered. If it is yours, contact support.', 409);
        }
    }

    /** What the person must create at their DNS provider. Shown while the domain is not yet verified. */
    public function instructions(TenantDomain $d): array
    {
        $out = [];
        if ($d->ownership_verified_at === null && $d->verification_token) {
            $out[] = ['step' => 'ownership', 'type' => 'TXT', 'name' => config('salora.domains.txt_prefix', '_salora-verification').'.'.$d->hostname, 'value' => 'salora-verify='.$d->verification_token,
                'note' => 'Proves you control this domain.'];
        }
        if ($d->routing_verified_at === null) {
            [$edgeHost, $edgeIps] = $this->edgeTarget($d);
            if ($edgeHost) {
                $out[] = ['step' => 'routing', 'type' => 'CNAME', 'name' => $d->hostname, 'value' => $edgeHost, 'note' => 'Sends visitors to the platform. For a bare (apex) domain that cannot have a CNAME, use the addresses below instead.'];
            }
            foreach ($edgeIps as $ip) {
                $out[] = ['step' => 'routing', 'type' => str_contains($ip, ':') ? 'AAAA' : 'A', 'name' => $d->hostname, 'value' => $ip, 'note' => 'An alternative to the CNAME, for a bare domain.'];
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- verification

    /**
     * Runs whatever check comes next for the domain and reports each in plain words. Safe to call repeatedly (a button, and a schedule).
     *
     * @return array{status: string, checks: array<int, array{check: string, ok: bool, message: string}>}
     */
    public function verify(TenantDomain $d, ?User $actor = null): array
    {
        $checks = [];
        $d->refresh();
        if (in_array($d->status, ['removed', 'suspended'], true)) {
            throw new DomainException('invalid_state', 'This domain is '.$d->status.'. Reinstate or register it again first.', 409);
        }
        if (in_array($d->status, ['pending_verification', 'ownership_verified'], true) && $d->verification_expires_at && $d->verification_expires_at->isPast()) {
            $this->fail($d, 'Verification was not completed in time. Start again to get a new record.');

            return ['status' => $d->status, 'checks' => [['check' => 'time', 'ok' => false, 'message' => $d->failed_reason]]];
        }
        if ($d->status === 'failed') {
            throw new DomainException('invalid_state', 'Verification failed. Start again to get a new record.', 409);
        }
        if ($d->status === 'pending_verification') {
            $checks[] = $this->checkOwnership($d, $actor);
        }
        if ($d->refresh()->status === 'ownership_verified') {
            $checks[] = $this->checkRouting($d, $actor);
        }
        if (in_array($d->refresh()->status, ['certificate_pending', 'active'], true)) {
            $checks[] = $this->checkCertificate($d, $actor);
        }

        return ['status' => $d->refresh()->status, 'checks' => $checks];
    }

    private function checkOwnership(TenantDomain $d, ?User $actor): array
    {
        $name = config('salora.domains.txt_prefix', '_salora-verification').'.'.$d->hostname;
        $expected = 'salora-verify='.$d->verification_token;
        $found = false;
        foreach ($this->dns->txt($name) as $value) {
            if (hash_equals($expected, trim((string) $value, "\" \t"))) {
                $found = true;
            }
        }
        if (! $found) {
            return ['check' => 'ownership', 'ok' => false, 'message' => "The TXT record {$name} was not found with the expected value. DNS changes can take a while to appear; try again in a few minutes."];
        }
        $d->forceFill(['ownership_verified_at' => now(), 'status' => 'ownership_verified', 'verification_token' => null])->save();
        $this->audited('domain.ownership_verified', $d, $actor, ['hostname' => $d->hostname]);

        return ['check' => 'ownership', 'ok' => true, 'message' => 'Ownership confirmed.'];
    }

    private function checkRouting(TenantDomain $d, ?User $actor): array
    {
        [$edgeHost, $edgeIps] = $this->edgeTarget($d);
        if (! $edgeHost && ! $edgeIps) {
            return ['check' => 'routing', 'ok' => false, 'message' => 'This platform has no routing target configured, so routing cannot be verified.'];
        }
        $ok = false;
        if ($edgeHost) {
            $ok = in_array(mb_strtolower(rtrim($edgeHost, '.')), $this->dns->cname($d->hostname), true);
        }
        if (! $ok && $edgeIps) {
            $ok = count(array_intersect($edgeIps, $this->dns->addresses($d->hostname))) > 0;
        }
        if (! $ok) {
            return ['check' => 'routing', 'ok' => false, 'message' => 'The hostname does not point at the platform yet. Create the CNAME (or the address records) shown, then check again.'];
        }
        $d->forceFill(['routing_verified_at' => now(), 'status' => 'certificate_pending'])->save();
        $this->audited('domain.routing_verified', $d, $actor, ['hostname' => $d->hostname]);

        return ['check' => 'routing', 'ok' => true, 'message' => 'The hostname points at the platform.'];
    }

    /**
     * Looks at the certificate the hostname serves. A pending domain becomes active only here, when a serving certificate is found and both
     * proofs are on record. For an active domain this records the certificate's state and never switches the domain off by itself.
     */
    public function checkCertificate(TenantDomain $d, ?User $actor = null): array
    {
        $d->refresh();
        if (! in_array($d->status, ['certificate_pending', 'active'], true)) {
            throw new DomainException('invalid_state', 'A certificate is checked only for a verified domain.', 409);
        }
        $report = $this->certificates->check($d->hostname);
        $before = $d->certificate_status;
        $d->forceFill(['certificate_status' => $report->status, 'certificate_expires_at' => $report->expiresAt, 'certificate_issuer' => $report->issuer, 'certificate_checked_at' => now()])->save();
        if ($before !== $report->status) {
            $this->audited('domain.certificate_status_changed', $d, $actor, ['hostname' => $d->hostname, 'from' => $before, 'to' => $report->status]);
        }
        if ($d->status === 'certificate_pending') {
            if ($report->isServing() && $d->bothProofsDone()) {
                $this->activate($d, $actor);

                return ['check' => 'certificate', 'ok' => true, 'message' => 'The certificate is in place and the domain is active.'];
            }

            return ['check' => 'certificate', 'ok' => false, 'message' => $this->certificateAdvice($d, $report)];
        }

        return ['check' => 'certificate', 'ok' => $report->isServing(), 'message' => $report->isServing() ? 'The certificate is valid.' : ($report->message ?? 'The certificate needs attention.')];
    }

    private function activate(TenantDomain $d, ?User $actor): void
    {
        if (! $d->bothProofsDone()) {
            throw new DomainException('not_verified', 'A domain cannot be activated before its ownership and routing are verified.', 409);
        }
        DB::transaction(function () use ($d) {
            $d->forceFill(['status' => 'active', 'activated_at' => now(), 'suspended_at' => null, 'suspended_reason' => null])->save();
            $hasPrimary = TenantDomain::query()->where('organization_id', $d->organization_id)->where('purpose', $d->purpose)->whereNotNull('primary_slot')->exists();
            if (! $hasPrimary) {
                $d->forceFill(['primary_slot' => $d->organization_id.':'.$d->purpose])->save();
            }
        });
        $this->directory->forget($d->hostname);
        $this->audited('domain.activated', $d, $actor, ['hostname' => $d->hostname]);
    }

    private function certificateAdvice(TenantDomain $d, CertificateReport $r): string
    {
        $managed = $d->certificate_mode === 'managed';

        return match ($r->status) {
            'unreachable' => $managed ? 'No certificate is being served yet. The platform issues it automatically once the hostname points here; this can take a few minutes. Check again shortly.' : 'No TLS service answers at this hostname yet. Install your certificate and check again.',
            'expired' => 'The certificate being served has expired. Install a current one.',
            'mismatch' => 'The certificate being served is not issued for this hostname.',
            'untrusted' => 'The certificate being served is not issued by a trusted authority.',
            default => $r->message ?? 'The certificate is not ready yet.',
        };
    }

    // ---------------------------------------------------------------- changes

    public function suspend(TenantDomain $d, string $reason, ?User $actor = null): TenantDomain
    {
        $d->refresh();
        if (! in_array($d->status, ['active', 'certificate_pending'], true)) {
            throw new DomainException('invalid_state', 'Only a verified domain can be suspended.', 409);
        }
        $d->forceFill(['status' => 'suspended', 'suspended_at' => now(), 'suspended_reason' => mb_substr(trim($reason), 0, 300), 'primary_slot' => null])->save();
        $this->directory->forget($d->hostname);
        $this->audited('domain.suspended', $d, $actor, ['hostname' => $d->hostname, 'reason' => $d->suspended_reason]);

        return $d;
    }

    /** Back into service only after the routing is confirmed again; the certificate check then decides whether it is active. */
    public function reinstate(TenantDomain $d, ?User $actor = null): TenantDomain
    {
        $d->refresh();
        if ($d->status !== 'suspended' || ! $d->bothProofsDone()) {
            throw new DomainException('invalid_state', 'Only a suspended, previously verified domain can be reinstated.', 409);
        }
        $routing = $this->checkRouting($d->forceFill(['status' => 'ownership_verified']), $actor);
        if (! $routing['ok']) {
            $d->forceFill(['status' => 'suspended'])->save();
            throw new DomainException('verification_failed', $routing['message'], 422);
        }
        $d->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();
        $this->audited('domain.reinstated', $d, $actor, ['hostname' => $d->hostname]);
        $this->checkCertificate($d->refresh(), $actor);

        return $d->refresh();
    }

    public function remove(TenantDomain $d, ?User $actor = null): TenantDomain
    {
        $d->refresh();
        if ($d->status === 'removed') {
            return $d;
        }
        $d->forceFill(['status' => 'removed', 'removed_at' => now(), 'released_after' => now()->addDays((int) config('salora.domains.cooling_off_days', 30)), 'primary_slot' => null, 'verification_token' => null])->save();
        $this->directory->forget($d->hostname);
        $this->audited('domain.removed', $d, $actor, ['hostname' => $d->hostname]);

        return $d;
    }

    public function makePrimary(TenantDomain $d, ?User $actor = null): TenantDomain
    {
        $d->refresh();
        if ($d->status !== 'active') {
            throw new DomainException('invalid_state', 'Only an active domain can be the primary one.', 409);
        }
        DB::transaction(function () use ($d) {
            TenantDomain::query()->where('organization_id', $d->organization_id)->where('purpose', $d->purpose)->where('id', '<>', $d->id)->update(['primary_slot' => null]);
            $d->forceFill(['primary_slot' => $d->organization_id.':'.$d->purpose])->save();
        });
        $this->audited('domain.made_primary', $d, $actor, ['hostname' => $d->hostname, 'purpose' => $d->purpose]);

        return $d;
    }

    /** From 'failed' back to the start, with a new record to create. */
    public function retry(TenantDomain $d, ?User $actor = null): TenantDomain
    {
        $d->refresh();
        if ($d->status !== 'failed') {
            throw new DomainException('invalid_state', 'Only a failed verification can be started again.', 409);
        }
        $d->forceFill(['status' => 'pending_verification', 'failed_reason' => null, 'ownership_verified_at' => null, 'routing_verified_at' => null, 'verification_token' => bin2hex(random_bytes(24)),
            'verification_expires_at' => now()->addDays((int) config('salora.domains.verification_ttl_days', 7))])->save();
        $this->audited('domain.retried', $d, $actor, ['hostname' => $d->hostname]);

        return $d;
    }

    // ---------------------------------------------------------------- upkeep (scheduled)

    /** Domains whose verification window has passed become 'failed'. */
    public function expireStale(): int
    {
        $n = 0;
        foreach (TenantDomain::query()->whereIn('status', ['pending_verification', 'ownership_verified'])->where('verification_expires_at', '<', now())->get() as $d) {
            $this->fail($d, 'Verification was not completed in time. Start again to get a new record.');
            $n++;
        }

        return $n;
    }

    /** A removed hostname is released for anyone to register once its cooling-off period has passed. */
    public function releaseRemoved(): int
    {
        return TenantDomain::query()->where('status', 'removed')->where('released_after', '<', now())->delete();
    }

    // ---------------------------------------------------------------- the edge's question

    /** May a certificate be issued for this hostname? Yes only for a domain with both proofs done that is not suspended or removed. */
    public function edgeMayIssue(string $rawHostname): bool
    {
        try {
            $host = Hostname::normalize($rawHostname);
        } catch (DomainException) {
            return false;
        }

        return TenantDomain::query()->where('hostname', $host)->whereIn('status', ['certificate_pending', 'active'])->whereNotNull('ownership_verified_at')->whereNotNull('routing_verified_at')->exists();
    }

    // ---------------------------------------------------------------- helpers

    private function fail(TenantDomain $d, string $reason): void
    {
        $d->forceFill(['status' => 'failed', 'failed_reason' => $reason, 'verification_token' => null])->save();
        $this->audited('domain.failed', $d, null, ['hostname' => $d->hostname, 'reason' => $reason]);
    }

    /** @return array{0: ?string, 1: array<int, string>} the CNAME target and the addresses a domain must point at */
    private function edgeTarget(TenantDomain $d): array
    {
        $env = $d->environment;

        return [
            $env?->edge_hostname ?: config('salora.domains.edge_hostname'),
            array_values(array_filter((array) ($env?->edge_addresses ?: config('salora.domains.edge_addresses', [])))),
        ];
    }

    private function environmentFor(Organization $org): ?string
    {
        if (! $org->deployment_instance_id) {
            return null;
        }

        return DB::table('deployment_environments')->where('instance_id', $org->deployment_instance_id)->where('kind', 'production')->value('id');
    }

    private function audited(string $action, TenantDomain $d, ?User $actor, array $changes): void
    {
        $this->audit->record($action, ['organization_id' => $d->organization_id, 'actor_user_id' => $actor?->id, 'entity_type' => 'tenant_domain', 'entity_id' => $d->id, 'changes' => $changes]);
    }
}
