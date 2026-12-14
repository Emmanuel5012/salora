<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Delivery phase 5: TWO REAL INSTANCES of the application as separate operating-system processes.
 *
 *   central  : `php -S` serving the real HTTP API, with its own database, cache and storage (the "hub")
 *   hospital : `php artisan connector:run` with a DIFFERENT database, cache and storage, and NO server at all (an outbound-only connector)
 *
 * Both run in a temporary folder and are told, through their environment, to use their own SQLite files, so the developer's database is never touched.
 * Nothing here is faked: the connector talks to the hub over real HTTP. What it does not cover: TLS, a real network between hosts, a real
 * hospital scheduler (a stand-in handler decides), and load. Test ids C1, C2, E1 (partly) in documentation/TESTING_STRATEGY.md.
 *
 * @group harness
 */
class ConnectorHarnessTest extends TestCase
{
    private string $dir;

    private int $port;

    /** @var resource|null */
    private $server = null;

    private array $central = [];

    private array $hospital = [];

    private array $creds = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (is_file(base_path('bootstrap/cache/config.php'))) {
            $this->markTestSkipped('A cached configuration would make the child processes ignore their own environment.');
        }
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'salora-harness-'.bin2hex(random_bytes(4));
        foreach (['central', 'hospital'] as $who) {
            foreach (['framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $sub) {
                mkdir($this->dir.DIRECTORY_SEPARATOR.$who.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $sub), 0777, true);
            }
            touch($this->dir.DIRECTORY_SEPARATOR.$who.DIRECTORY_SEPARATOR."$who.sqlite");
        }
        $this->port = $this->freePort();
        $base = $this->baseEnv();
        $this->central = $base + $this->instanceEnv('central') + ['SALORA_ROLES' => 'hms,central'];
        $this->hospital = $base + $this->instanceEnv('hospital') + [
            'SALORA_ROLES' => 'hms', 'CONNECTOR_CENTRAL_URL' => "http://127.0.0.1:{$this->port}/integration/v1", 'CONNECTOR_ALLOW_INSECURE_HTTP' => '1',
            'CONNECTOR_HANDLER' => \Tests\Support\HarnessHandler::class, 'CONNECTOR_CLIENT' => \Tests\Support\FlakyAckClient::class, 'HARNESS_CRASH_FLAG' => $this->dir.DIRECTORY_SEPARATOR.'crash.flag',
        ];
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        $this->rmrf($this->dir ?? '');
        parent::tearDown();
    }

    // ---------------------------------------------------------------- the scenario

    public function test_c1_a_hospital_with_its_own_database_and_no_inbound_access_runs_the_whole_booking_flow(): void
    {
        $this->bootHub();
        $this->ok($this->artisan_('hospital', ['migrate', '--force']));

        // The hospital publishes its profile through the connector (an outbound call), and the platform approves it.
        $file = $this->dir.DIRECTORY_SEPARATOR.'profile.json';
        file_put_contents($file, json_encode(['profile' => ['external_id' => 'HARNESS', 'version' => 1, 'display_name' => 'Harness Hospital', 'facility_type' => 'hospital', 'state' => 'Lagos', 'city' => 'Ikeja',
            'phone' => '08031234567', 'accepts_booking_requests' => true, 'booking_response_window_hours' => 72], 'items' => [['kind' => 'service', 'external_id' => 'CONSULT', 'version' => 1, 'name' => 'General consultation', 'category' => 'consultation']]]));
        $pub = $this->artisan_('hospital', ['connector:publish', $file]);
        $this->assertSame(0, $pub['code'], $pub['out']);
        $this->assertStringContainsString('pending_review', $pub['out']);
        $this->assertSame(404, $this->http('GET', '/api/v1/public/facilities/harness-hospital')['status'], 'Invisible until approved.');
        $this->ctl('approve-profile', 'HARNESS');
        $this->assertSame(200, $this->http('GET', '/api/v1/public/facilities/harness-hospital')['status']);

        // A visitor asks for an appointment on the hub.
        $ref1 = $this->visitorRequest(['preferred_window' => 'morning']);
        $this->assertSame('new', $this->lookup($ref1)['data']['status']);

        // One pass of the connector: pull, hand to the hospital's scheduler, send the decision, acknowledge.
        $run = $this->connector();
        $this->assertSame(0, $run['code'], $run['out']);
        $this->assertStringContainsString('pulled=2 handled=2', $run['out'], 'The profile review decision and the booking request.');
        $seen = $this->lookup($ref1)['data'];
        $this->assertSame('confirmed', $seen['status']);
        $this->assertStringStartsWith('HOSP-', $this->ctl('booking', $ref1)['hospital_reference']);
        $this->assertSame(['new/visitor', 'confirmed/hospital'], $this->ctl('booking', $ref1)['history']);

        // The hospital's data stayed on the hospital's side: its own database holds the request, the hub's holds no hospital inbox.
        $hospitalDb = new \PDO('sqlite:'.$this->dir.DIRECTORY_SEPARATOR.'hospital'.DIRECTORY_SEPARATOR.'hospital.sqlite');
        $this->assertSame('1', (string) $hospitalDb->query('select count(*) from connector_booking_inbox')->fetchColumn());
        $this->assertSame('0', (string) $hospitalDb->query('select count(*) from organizations')->fetchColumn(), 'The hospital instance holds no hub tenant data.');
        $this->assertSame(0, $this->ctl('counts')['webhooks'], 'The hub has no address to call: the hospital is reached only by its own outbound polling.');
        $this->assertSame(0, $this->ctl('counts')['patients'], 'No patient was created anywhere by a request.');
    }

    public function test_c2_a_disconnected_hospital_catches_up_in_order_and_a_lost_acknowledgement_does_not_repeat_a_decision(): void
    {
        $this->bootHub();
        $this->ok($this->artisan_('hospital', ['migrate', '--force']));
        $this->publishAndApprove();

        // The hospital's connector is not running: three requests queue up on the hub (one the hospital will reject).
        $a = $this->visitorRequest(['preferred_window' => 'morning']);
        $b = $this->visitorRequest(['preferred_window' => 'evening', 'phone' => '0802 111 2222']);
        $c = $this->visitorRequest(['preferred_window' => 'afternoon', 'phone' => '0803 777 8888']);
        foreach ([$a, $b, $c] as $ref) {
            $this->assertSame('new', $this->lookup($ref, $ref === $b ? '0802 111 2222' : ($ref === $c ? '0803 777 8888' : '0803 123 4567'))['data']['status']);
        }

        // Reconnect: everything arrives, in order, once.
        $run = $this->connector();
        $this->assertStringContainsString('pulled=3 handled=3', $run['out']);
        $this->assertSame('confirmed', $this->lookup($a)['data']['status']);
        $this->assertSame('declined', $this->lookup($b, '0802 111 2222')['data']['status']);
        $this->assertSame('We have no evening clinic.', $this->lookup($b, '0802 111 2222')['data']['message']);
        $this->assertSame('confirmed', $this->lookup($c, '0803 777 8888')['data']['status']);
        $again = $this->connector();
        $this->assertStringContainsString('pulled=0', $again['out'], 'Nothing is delivered twice once acknowledged.');

        // A lost acknowledgement: the decision reaches the hub, then the connector dies before acknowledging.
        $d = $this->visitorRequest(['preferred_window' => 'morning', 'phone' => '0803 555 4444']);
        touch($this->hospital['HARNESS_CRASH_FLAG']);
        $crashed = $this->connector();
        $this->assertSame(9, $crashed['code'], 'The connector died before acknowledging.');
        $this->assertSame('confirmed', $this->lookup($d, '0803 555 4444')['data']['status'], 'The decision had already been sent.');
        $this->assertContains('booking.requested/delivered', $this->ctl('booking', $d)['events'], 'The hub still counts the event as unacknowledged.');

        $recovered = $this->connector();
        $this->assertSame(0, $recovered['code'], $recovered['out']);
        $this->assertStringContainsString('pulled=1 handled=0 skipped=1', $recovered['out'], 'Offered again, recognised as already handled, only acknowledged.');
        $after = $this->ctl('booking', $d);
        $this->assertSame(['new/visitor', 'confirmed/hospital'], $after['history'], 'One decision, not two.');
        $this->assertSame(['booking.requested/acknowledged'], $after['events']);
        $hospitalDb = new \PDO('sqlite:'.$this->dir.DIRECTORY_SEPARATOR.'hospital'.DIRECTORY_SEPARATOR.'hospital.sqlite');
        $this->assertSame('4', (string) $hospitalDb->query('select count(*) from connector_booking_inbox')->fetchColumn(), 'The hospital handled each request exactly once.');
        $this->assertSame('4', (string) $hospitalDb->query("select count(*) from connector_outbox where status = 'sent'")->fetchColumn());
    }

    public function test_c3_when_the_hub_is_down_the_connector_keeps_its_work_and_recovers_when_it_returns(): void
    {
        $this->bootHub();
        $this->ok($this->artisan_('hospital', ['migrate', '--force']));
        $this->publishAndApprove();
        $ref = $this->visitorRequest(['preferred_window' => 'morning']);

        $this->stopServer();
        $down = $this->connector();
        $this->assertSame(1, $down['code']);
        $this->assertStringContainsString('unreachable', $down['out']);

        $this->startServer();
        $up = $this->connector();
        $this->assertSame(0, $up['code'], $up['out']);
        $this->assertSame('confirmed', $this->lookup($ref)['data']['status']);
    }

    public function test_c4_wrong_credentials_fail_clearly_and_change_nothing(): void
    {
        $this->bootHub();
        $this->ok($this->artisan_('hospital', ['migrate', '--force']));
        $this->publishAndApprove();
        $ref = $this->visitorRequest(['preferred_window' => 'morning']);
        $good = $this->hospital;
        $this->hospital['CONNECTOR_CLIENT_SECRET'] = 'scs_wrong';
        $bad = $this->connector();
        $this->assertSame(1, $bad['code']);
        $this->assertStringContainsString('invalid_client', $bad['out']);
        $this->assertSame('new', $this->lookup($ref)['data']['status']);
        $this->hospital = $good;
        $this->assertSame(0, $this->connector()['code']);
        $this->assertSame('confirmed', $this->lookup($ref)['data']['status']);
    }

    // ---------------------------------------------------------------- scaffolding

    private function bootHub(): void
    {
        $r = $this->run_([PHP_BINARY, base_path('tests/Support/harness/central_ctl.php'), 'init'], $this->central, 240);
        $this->assertSame(0, $r['code'], 'Hub setup failed: '.$r['out']);
        $this->creds = $this->lastJson($r['out']);
        $this->assertNotEmpty($this->creds['client_secret'], 'no credentials were created');
        $this->hospital['CONNECTOR_CLIENT_ID'] = $this->creds['client_id'];
        $this->hospital['CONNECTOR_CLIENT_SECRET'] = $this->creds['client_secret'];
        $this->startServer();
    }

    private function publishAndApprove(): void
    {
        $file = $this->dir.DIRECTORY_SEPARATOR.'profile.json';
        file_put_contents($file, json_encode(['profile' => ['external_id' => 'HARNESS', 'version' => 1, 'display_name' => 'Harness Hospital', 'facility_type' => 'hospital', 'state' => 'Lagos', 'city' => 'Ikeja',
            'phone' => '08031234567', 'accepts_booking_requests' => true, 'booking_response_window_hours' => 72], 'items' => [['kind' => 'service', 'external_id' => 'CONSULT', 'version' => 1, 'name' => 'General consultation', 'category' => 'consultation']]]));
        $pub = $this->artisan_('hospital', ['connector:publish', $file]);
        $this->assertSame(0, $pub['code'], $pub['out']);
        $this->ctl('approve-profile', 'HARNESS');
        $this->connector();                                                     // acknowledges the review-decision event so counts below start clean
    }

    private function visitorRequest(array $extra = []): string
    {
        $res = $this->http('POST', '/api/v1/public/facilities/harness-hospital/booking-requests', array_merge(['name' => 'Chidi Okeke', 'phone' => '0803 123 4567',
            'preferred_date' => date('Y-m-d', strtotime('+3 days')), 'preferred_window' => 'morning', 'consent' => true], $extra));
        $this->assertSame(201, $res['status'], json_encode($res));

        return $res['json']['data']['reference'];
    }

    private function lookup(string $ref, string $phone = '0803 123 4567'): array
    {
        $res = $this->http('POST', '/api/v1/public/booking-requests/lookup', ['reference' => $ref, 'phone' => $phone]);
        $this->assertSame(200, $res['status'], json_encode($res));

        return $res['json'];
    }

    private function connector(): array
    {
        return $this->artisan_('hospital', ['connector:run', '--once']);
    }

    private function ctl(string ...$args): array
    {
        $r = $this->run_([PHP_BINARY, base_path('tests/Support/harness/central_ctl.php'), ...$args], $this->central, 120);
        $this->assertSame(0, $r['code'], $r['out']);

        return $this->lastJson($r['out']);
    }

    /** Runs `php artisan ...` as the given instance. @return array{code: int, out: string} */
    private function artisan_(string $who, array $args): array
    {
        return $this->run_([PHP_BINARY, base_path('artisan'), ...$args], $who === 'central' ? $this->central : $this->hospital, 240);
    }

    private function ok(array $r): void
    {
        $this->assertSame(0, $r['code'], $r['out']);
    }

    /** @return array{code: int, out: string} */
    private function run_(array $cmd, array $env, int $timeout): array
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        $this->assertIsResource($p);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = time() + $timeout;
        while (true) {
            $out .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            $st = proc_get_status($p);
            if (! $st['running']) {
                $code = $st['exitcode'];
                break;
            }
            if (time() > $deadline) {
                proc_terminate($p);
                $code = -1;
                $out .= "\n[timed out]";
                break;
            }
            usleep(50000);
        }
        $out .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($p);

        return ['code' => $code, 'out' => $out];
    }

    private function startServer(): void
    {
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", '-t', base_path('public')], [0 => ['pipe', 'r'], 1 => ['file', $this->dir.DIRECTORY_SEPARATOR.'server.log', 'a'], 2 => ['file', $this->dir.DIRECTORY_SEPARATOR.'server.log', 'a']], $pipes, base_path(), $this->central);
        for ($i = 0; $i < 100; $i++) {
            if (@file_get_contents("http://127.0.0.1:{$this->port}/api/v1/health", false, stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]])) !== false) {
                return;
            }
            usleep(200000);
        }
        $this->fail('The hub did not start. '.@file_get_contents($this->dir.DIRECTORY_SEPARATOR.'server.log'));
    }

    private function stopServer(): void
    {
        if ($this->server) {
            $st = proc_get_status($this->server);
            if ($st['running'] && PHP_OS_FAMILY === 'Windows') {
                exec('taskkill /F /T /PID '.(int) $st['pid'].' 2>NUL');
            } else {
                proc_terminate($this->server);
            }
            proc_close($this->server);
            $this->server = null;
            usleep(300000);
        }
    }

    /** @return array{status: int, json: ?array} */
    private function http(string $method, string $path, ?array $body = null): array
    {
        $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => 30, 'ignore_errors' => true, 'header' => "Content-Type: application/json\r\nAccept: application/json\r\n", 'content' => $body ? json_encode($body) : '']]);
        $raw = @file_get_contents("http://127.0.0.1:{$this->port}{$path}", false, $ctx);
        preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);

        return ['status' => (int) ($m[1] ?? 0), 'json' => $raw ? json_decode($raw, true) : null];
    }

    private function lastJson(string $out): array
    {
        $lines = array_filter(array_map('trim', explode("\n", $out)));
        foreach (array_reverse($lines) as $line) {
            $j = json_decode($line, true);
            if (is_array($j)) {
                return $j;
            }
        }
        $this->fail('No JSON in output: '.$out);
    }

    private function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) parse_url('tcp://'.stream_socket_get_name($s, false), PHP_URL_PORT);
        fclose($s);

        return $port;
    }

    /** The environment each child process gets: the machine's own (PATH and friends) plus settings that point it at its own files only. */
    private function baseEnv(): array
    {
        $env = [];
        foreach (['PATH', 'Path', 'SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'COMSPEC', 'PATHEXT', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'HOME', 'WINDIR'] as $k) {
            if (($v = getenv($k)) !== false) {
                $env[$k] = $v;
            }
        }

        return $env + ['APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => (string) config('app.key'), 'APP_URL' => 'http://127.0.0.1', 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file',
            'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log', 'LOG_CHANNEL' => 'single', 'DB_CONNECTION' => 'sqlite', 'DB_URL' => '', 'BCRYPT_ROUNDS' => '4', 'INTEGRATION_REQUIRE_HTTPS' => '0',
            'SALORA_ENFORCE_HOSTS' => '0', 'MARKETPLACE_BOOKING_RATE_PER_HOUR' => '1000', 'MARKETPLACE_BOOKING_RATE_PER_MINUTE' => '1000', 'MARKETPLACE_LOOKUP_RATE_PER_MINUTE' => '1000', 'EDGE_SHARED_SECRET' => '', 'TRUSTED_PROXIES' => '', 'PHP_CLI_SERVER_WORKERS' => '1'];
    }

    private function instanceEnv(string $who): array
    {
        $root = $this->dir.DIRECTORY_SEPARATOR.$who;

        return ['DB_DATABASE' => $root.DIRECTORY_SEPARATOR."$who.sqlite", 'LARAVEL_STORAGE_PATH' => $root.DIRECTORY_SEPARATOR.'storage'];
    }

    private function rmrf(string $path): void
    {
        if ($path === '' || ! file_exists($path) || ! str_contains($path, 'salora-harness-')) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                $this->rmrf($path.DIRECTORY_SEPARATOR.$f);
            }
        }
        @rmdir($path);
    }
}
