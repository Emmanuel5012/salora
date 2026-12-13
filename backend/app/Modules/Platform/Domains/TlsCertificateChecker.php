<?php

namespace App\Modules\Platform\Domains;

use Carbon\CarbonImmutable;

/**
 * Connects to a hostname over TLS and reports on the certificate it serves: whether it is trusted, matches the name and when it expires.
 * First a strict connection (trusted chain and name). If that fails, a second connection that does not verify, only to read the certificate and
 * say why it is not good (expired, wrong name, or not issued by a trusted authority). If even that fails, the host is unreachable.
 */
class TlsCertificateChecker implements CertificateChecker
{
    /** @param string|null $connectTo "host:port" to connect to instead of the hostname on 443 (the name is still sent as SNI); used by tests */
    public function __construct(private readonly ?string $connectTo = null, private readonly ?string $caFile = null, private readonly int $timeout = 8) {}

    public function check(string $hostname): CertificateReport
    {
        $target = $this->connectTo ?? $hostname.':443';
        $strict = $this->fetch($hostname, $target, true);
        $cert = $strict ?? $this->fetch($hostname, $target, false);
        if ($cert === null) {
            return new CertificateReport('unreachable', message: 'No TLS connection could be made to this hostname.');
        }
        $info = openssl_x509_parse($cert);
        if (! is_array($info)) {
            return new CertificateReport('unreachable', message: 'The certificate could not be read.');
        }
        $expires = CarbonImmutable::createFromTimestampUTC((int) $info['validTo_time_t']);
        $names = $this->names($info);
        $issuer = (string) ($info['issuer']['O'] ?? $info['issuer']['CN'] ?? '');
        $base = ['issuer' => $issuer ?: null, 'expiresAt' => $expires, 'names' => $names];

        if ($expires->isPast()) {
            return new CertificateReport('expired', ...$base, message: 'The certificate has expired.');
        }
        if (! $this->matches($hostname, $names)) {
            return new CertificateReport('mismatch', ...$base, message: 'The certificate is not issued for this hostname.');
        }
        if ($strict === null) {
            return new CertificateReport('untrusted', ...$base, message: 'The certificate is not issued by a trusted authority.');
        }
        $warn = max([0, ...array_map('intval', (array) config('salora.domains.certificate_warn_days', [30]))]);
        $status = now()->diffInDays($expires, false) <= $warn ? 'expiring' : 'valid';

        return new CertificateReport($status, ...$base);
    }

    /** @return \OpenSSLCertificate|null */
    private function fetch(string $hostname, string $target, bool $strict)
    {
        $ssl = ['capture_peer_cert' => true, 'SNI_enabled' => true, 'SNI_server_name' => $hostname, 'peer_name' => $hostname, 'verify_peer' => $strict, 'verify_peer_name' => $strict, 'allow_self_signed' => false];
        if ($strict && $this->caFile) {
            $ssl['cafile'] = $this->caFile;
        }
        $stream = @stream_socket_client('tls://'.$target, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
        if (! $stream) {
            return null;
        }
        $params = stream_context_get_params($stream);
        fclose($stream);

        return $params['options']['ssl']['peer_certificate'] ?? null;
    }

    /** @return array<int, string> */
    private function names(array $info): array
    {
        $names = [];
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 'DNS:')) {
                $names[] = mb_strtolower(substr($part, 4));
            }
        }
        if ($names === [] && isset($info['subject']['CN'])) {
            $names[] = mb_strtolower((string) $info['subject']['CN']);
        }

        return $names;
    }

    /** @param array<int, string> $names */
    private function matches(string $host, array $names): bool
    {
        $host = mb_strtolower($host);
        foreach ($names as $n) {
            if ($n === $host) {
                return true;
            }
            if (str_starts_with($n, '*.') && substr_count($n, '.') === substr_count($host, '.') && str_ends_with($host, substr($n, 1)) && ! str_starts_with($host, '.')) {
                return true;
            }
        }

        return false;
    }
}
