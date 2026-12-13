<?php

namespace App\Modules\Platform\Domains;

use App\Modules\Platform\Models\TenantDomain;
use Illuminate\Support\Facades\Cache;

/**
 * Answers "is this an ACTIVE customer domain, and whose?" quickly (a short cache), for the host guard and the presentation endpoint.
 * The answer is a hint about presentation. It is never used to decide what anyone may access.
 */
class HostDirectory
{
    private const TTL_SECONDS = 60;

    /** @return array{id: string, organization_id: string, hostname: string, purpose: string, facility_id: ?string}|null */
    public function active(string $host): ?array
    {
        $host = mb_strtolower(rtrim($host, '.'));

        return Cache::remember($this->key($host), self::TTL_SECONDS, function () use ($host) {
            $d = TenantDomain::query()->where('hostname', $host)->where('status', 'active')->first();

            return $d ? ['id' => $d->id, 'organization_id' => $d->organization_id, 'hostname' => $d->hostname, 'purpose' => $d->purpose, 'facility_id' => $d->facility_id] : null;
        });
    }

    public function forget(string $host): void
    {
        Cache::forget($this->key(mb_strtolower(rtrim($host, '.'))));
    }

    private function key(string $host): string
    {
        return 'domains.active.'.md5($host);
    }
}
