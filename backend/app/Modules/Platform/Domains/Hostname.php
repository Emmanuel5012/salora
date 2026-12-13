<?php

namespace App\Modules\Platform\Domains;

/**
 * Turns what a person typed into the one form a hostname is stored and compared in, or refuses it.
 * Lower case, ASCII (internationalized names become punycode), fully qualified, no trailing dot. Never an address, a wildcard,
 * a URL, a reserved name, or one of this platform's own hosts.
 */
class Hostname
{
    public static function normalize(string $raw): string
    {
        $h = mb_strtolower(trim($raw));
        $h = rtrim($h, '.');
        if ($h === '' || preg_match('~[\s/\\\\:@?#*,;]~u', $h)) {
            throw new DomainException('invalid_hostname', 'Enter just the hostname, for example portal.hospital.com.ng (no https://, path, port or wildcard).');
        }
        if (preg_match('/^[0-9.]+$/', $h) || str_contains($h, '[')) {
            throw new DomainException('invalid_hostname', 'An IP address cannot be used as a domain. Use a hostname.');
        }
        if (! preg_match('/^[\x20-\x7e]+$/', $h)) {
            if (! function_exists('idn_to_ascii')) {
                throw new DomainException('invalid_hostname', 'Use an ASCII hostname.');
            }
            $ascii = idn_to_ascii($h, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                throw new DomainException('invalid_hostname', 'That is not a valid internationalized hostname.');
            }
            $h = $ascii;
        }
        $labels = explode('.', $h);
        if (count($labels) < 2 || strlen($h) > 253) {
            throw new DomainException('invalid_hostname', 'Use a full hostname with at least two parts, for example hms.hospital.com.ng.');
        }
        foreach ($labels as $label) {
            if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                throw new DomainException('invalid_hostname', 'Hostnames use letters, digits and hyphens only, up to 63 characters per part.');
            }
        }
        if (preg_match('/^[0-9]+$/', end($labels))) {
            throw new DomainException('invalid_hostname', 'The last part of a hostname cannot be all digits.');
        }
        self::assertNotReserved($h);

        return $h;
    }

    public static function assertNotReserved(string $host): void
    {
        foreach ((array) config('salora.domains.blocked_suffixes', []) as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                throw new DomainException('hostname_reserved', 'That name is reserved and cannot be used as a customer domain.');
            }
        }
        if (self::isPlatformHost($host)) {
            throw new DomainException('hostname_reserved', 'That name belongs to the platform and cannot be used as a customer domain.');
        }
    }

    /** One of this platform's own hosts (exact, or matching a `*.suffix` entry), or the edge target itself. */
    public static function isPlatformHost(string $host): bool
    {
        $host = mb_strtolower(rtrim($host, '.'));
        $patterns = (array) config('salora.deployment.platform_hosts', []);
        if ($edge = config('salora.domains.edge_hostname')) {
            $patterns[] = $edge;
        }
        foreach ($patterns as $p) {
            $p = mb_strtolower(trim($p));
            if ($p === '') {
                continue;
            }
            if (str_starts_with($p, '*.')) {
                $suffix = substr($p, 1);                       // ".example.ng"
                if (str_ends_with($host, $suffix) || $host === substr($suffix, 1)) {
                    return true;
                }
            } elseif ($host === $p) {
                return true;
            }
        }

        return false;
    }
}
