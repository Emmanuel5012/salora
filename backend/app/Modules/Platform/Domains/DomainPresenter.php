<?php

namespace App\Modules\Platform\Domains;

use App\Modules\Platform\Models\TenantDomain;

/** The only shape in which a domain leaves the registry. The verification token appears only in the DNS instructions, and only while pending. */
class DomainPresenter
{
    public function __construct(private readonly DomainRegistry $registry) {}

    /** @return array<string, mixed> */
    public function present(TenantDomain $d, bool $forPlatform = false): array
    {
        $needsInstructions = ! in_array($d->status, ['active', 'removed'], true) && ! $d->bothProofsDone();

        return array_filter([
            'id' => $d->id,
            'hostname' => $d->hostname,
            'purpose' => $d->purpose,
            'facility_id' => $d->facility_id,
            'is_primary' => $d->isPrimary(),
            'status' => $d->status,
            'ownership_verified_at' => $d->ownership_verified_at?->toIso8601String(),
            'routing_verified_at' => $d->routing_verified_at?->toIso8601String(),
            'certificate_mode' => $d->certificate_mode,
            'certificate_status' => $d->certificate_status,
            'certificate_expires_at' => $d->certificate_expires_at?->toIso8601String(),
            'certificate_issuer' => $d->certificate_issuer,
            'certificate_checked_at' => $d->certificate_checked_at?->toIso8601String(),
            'activated_at' => $d->activated_at?->toIso8601String(),
            'verification_expires_at' => in_array($d->status, ['pending_verification', 'ownership_verified'], true) ? $d->verification_expires_at?->toIso8601String() : null,
            'suspended_reason' => $d->suspended_reason,
            'failed_reason' => $d->failed_reason,
            'released_after' => $d->released_after?->toIso8601String(),
            'organization_id' => $forPlatform ? $d->organization_id : null,
            'dns_instructions' => $needsInstructions ? $this->registry->instructions($d) : null,
            'created_at' => $d->created_at?->toIso8601String(),
        ], fn ($v) => $v !== null);
    }
}
