<?php

namespace Tests\Support;

use App\Modules\Platform\Domains\DnsResolver;

/** DNS as a test controls it: nothing resolves until the test says so. */
class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, array<int, string>> */
    private array $txt = [];

    /** @var array<string, array<int, string>> */
    private array $cname = [];

    /** @var array<string, array<int, string>> */
    private array $addresses = [];

    public int $lookups = 0;

    public function setTxt(string $name, string ...$values): static
    {
        $this->txt[mb_strtolower($name)] = $values;

        return $this;
    }

    public function setCname(string $host, string $target): static
    {
        $this->cname[mb_strtolower($host)] = [mb_strtolower(rtrim($target, '.'))];

        return $this;
    }

    public function setAddresses(string $host, string ...$ips): static
    {
        $this->addresses[mb_strtolower($host)] = $ips;

        return $this;
    }

    public function clear(string $host): static
    {
        $host = mb_strtolower($host);
        unset($this->cname[$host], $this->addresses[$host]);

        return $this;
    }

    public function txt(string $name): array
    {
        $this->lookups++;

        return $this->txt[mb_strtolower($name)] ?? [];
    }

    public function cname(string $host): array
    {
        $this->lookups++;

        return $this->cname[mb_strtolower($host)] ?? [];
    }

    public function addresses(string $host): array
    {
        $this->lookups++;

        return $this->addresses[mb_strtolower($host)] ?? [];
    }
}
