<?php

namespace Tests\Feature;

use App\Modules\Platform\Domains\TlsCertificateChecker;
use Tests\TestCase;

/** The certificate monitor against a REAL local TLS server (no network): trusted, wrong name, untrusted, unreachable. Expiry is covered with fakes. */
class CertificateCheckerTest extends TestCase
{
    private array $procs = [];

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->procs as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function ssl(array $extra = []): array
    {
        return $extra + ['config' => base_path('tests/Support/openssl-test.cnf')];
    }

    /** @return array{pem: string, port: int} a server presenting a self-signed certificate for $commonName */
    private function server(string $commonName, int $days = 2): array
    {
        $key = openssl_pkey_new($this->ssl(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]));
        $this->assertNotFalse($key, 'OpenSSL could not create a key: '.openssl_error_string());
        $csr = openssl_csr_new(['commonName' => $commonName, 'organizationName' => 'Test CA'], $key, $this->ssl(['digest_alg' => 'sha256']));
        // OpenSSL 3 refuses a negative validity, so an expired certificate is made valid for 0 days and the test waits until it has lapsed.
        $cert = openssl_csr_sign($csr, null, $key, max(0, $days), $this->ssl());
        if ($days <= 0) {
            sleep(2);
        }
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem, null, $this->ssl());
        $dir = sys_get_temp_dir();
        $pem = tempnam($dir, 'srv');
        $portFile = tempnam($dir, 'prt');
        file_put_contents($pem, $certPem.$keyPem);
        file_put_contents($portFile, '');
        $this->files[] = $pem;
        $this->files[] = $portFile;
        $proc = proc_open([PHP_BINARY, base_path('tests/Support/tls_server.php'), $pem, $portFile, '20'], [], $pipes);
        $this->procs[] = $proc;
        for ($i = 0; $i < 50 && trim((string) file_get_contents($portFile)) === ''; $i++) {
            usleep(100000);
        }
        $port = (int) trim((string) file_get_contents($portFile));
        $this->assertGreaterThan(0, $port, 'The test TLS server did not start.');

        return ['pem' => $pem, 'port' => $port];
    }

    public function test_c1_a_trusted_certificate_for_the_right_name_is_valid(): void
    {
        $s = $this->server('portal.stmarys.com.ng', 90);
        $report = (new TlsCertificateChecker("127.0.0.1:{$s['port']}", $s['pem'], 5))->check('portal.stmarys.com.ng');
        $this->assertSame('valid', $report->status, (string) $report->message);
        $this->assertTrue($report->isServing());
    }

    public function test_c1_a_certificate_close_to_expiry_is_flagged_expiring(): void
    {
        $s = $this->server('portal.stmarys.com.ng');                       // valid for only 2 days
        $report = (new TlsCertificateChecker("127.0.0.1:{$s['port']}", $s['pem'], 5))->check('portal.stmarys.com.ng');
        $this->assertSame('expiring', $report->status);
        $this->assertTrue($report->isServing());
        $this->assertTrue($report->expiresAt->isFuture());
    }

    public function test_c1_a_certificate_for_another_name_is_a_mismatch(): void
    {
        $s = $this->server('someone-else.example.org');
        $report = (new TlsCertificateChecker("127.0.0.1:{$s['port']}", $s['pem'], 5))->check('portal.stmarys.com.ng');
        $this->assertSame('mismatch', $report->status);
        $this->assertFalse($report->isServing());
    }

    public function test_c1_a_certificate_from_an_unknown_authority_is_untrusted(): void
    {
        $s = $this->server('portal.stmarys.com.ng');
        $report = (new TlsCertificateChecker("127.0.0.1:{$s['port']}", null, 5))->check('portal.stmarys.com.ng');   // no trust anchor given
        $this->assertSame('untrusted', $report->status);
        $this->assertFalse($report->isServing());
    }

    public function test_c1_an_expired_certificate_is_reported_expired(): void
    {
        $s = $this->server('portal.stmarys.com.ng', -2);
        $report = (new TlsCertificateChecker("127.0.0.1:{$s['port']}", $s['pem'], 5))->check('portal.stmarys.com.ng');
        $this->assertSame('expired', $report->status);
        $this->assertFalse($report->isServing());
    }

    public function test_c2_nothing_listening_is_unreachable(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) parse_url('tcp://'.stream_socket_get_name($sock, false), PHP_URL_PORT);
        fclose($sock);                                                      // the port is now closed
        $report = (new TlsCertificateChecker("127.0.0.1:$port", null, 2))->check('portal.stmarys.com.ng');
        $this->assertSame('unreachable', $report->status);
    }
}
