<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Portability\Portability;
use App\Modules\Platform\Portability\TenantExporter;
use App\Modules\Platform\Portability\TenantImporter;
use App\Modules\Platform\Services\Entitlements;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/**
 * Delivery phase 7: tenant export and import between two separate databases (the second is a second in-memory SQLite connection that has had the same migrations and seeders).
 * SQLite to SQLite only: a MySQL to MySQL move has not been run.
 */
class TenantPortabilityTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private Organization $org;

    private Organization $other;

    private User $admin;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Portable Hospital', 'professional');
        $this->other = $this->makeOrg('Neighbour Hospital', 'professional');
        $this->admin = $this->member($this->org, 'Hospital Administrator');
        $this->member($this->org, 'Doctor');
        $this->member($this->other, 'Hospital Administrator');
        $facility = $this->makeFacility($this->org, 'MAIN', 'Main campus');
        $this->makePatient($this->org, $facility, ['first_name' => 'Ada', 'last_name' => 'Okafor']);
        $this->makePatient($this->org, $facility, ['first_name' => 'Chi', 'last_name' => 'Eze']);
        $otherFacility = $this->makeFacility($this->other, 'MAIN', 'Neighbour campus');
        $this->makePatient($this->other, $otherFacility, ['first_name' => 'Neighbour', 'last_name' => 'Patient']);
        foreach (['one', 'two', 'three'] as $n) {
            app(AuditLogger::class)->record("test.event.{$n}", ['organization_id' => $this->org->id, 'entity_type' => 'organization', 'entity_id' => $this->org->id]);
        }
        // Things that must NOT travel.
        DB::table('tenant_domains')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $this->org->id, 'hostname' => 'portal.portable.ng', 'purpose' => 'staff_portal', 'status' => 'active', 'verification_token' => 'x', 'certificate_mode' => 'managed', 'certificate_status' => 'valid', 'created_at' => now(), 'updated_at' => now()]);
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'salora-export-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->rm($this->dir);
        parent::tearDown();
    }

    private function rm(string $d): void
    {
        if (! is_dir($d)) {
            return;
        }
        foreach (array_diff(scandir($d) ?: [], ['.', '..']) as $f) {
            is_dir("$d/$f") ? $this->rm("$d/$f") : unlink("$d/$f");
        }
        rmdir($d);
    }

    private function export(): array
    {
        $doc = $this->inTenant($this->org, fn () => DB::table('patients')->where('organization_id', $this->org->id)->value('id'));
        Storage::disk('local')->put("patients/{$this->org->id}/{$doc}/scan.pdf", 'PDF-BYTES-ONE');
        DB::table('patient_documents')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $this->org->id, 'patient_id' => $doc, 'category' => 'lab', 'original_name' => 'scan.pdf', 'mime' => 'application/pdf',
            'size_bytes' => 13, 'sha256' => hash('sha256', 'PDF-BYTES-ONE'), 'storage_path' => "patients/{$this->org->id}/{$doc}/scan.pdf", 'uploaded_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);

        return app(TenantExporter::class)->export($this->org->id, $this->dir);
    }

    /** Runs $fn as if the application were the second, empty deployment. */
    private function onTarget(callable $fn): mixed
    {
        if (! config('database.connections.target')) {
            config(['database.connections.target' => array_merge(config('database.connections.sqlite'), ['database' => ':memory:'])]);
            DB::connection('target');
            $previous = DB::getDefaultConnection();
            DB::setDefaultConnection('target');
            Artisan::call('migrate', ['--database' => 'target', '--force' => true]);
            $this->seed(DatabaseSeeder::class);
            DB::setDefaultConnection($previous);
        }
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('target');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        try {
            return $fn();
        } finally {
            DB::setDefaultConnection($previous);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        }
    }

    private function importOnTarget(array $options = []): array
    {
        return $this->onTarget(fn () => app(TenantImporter::class)->import($this->dir, $options));
    }

    private function refused(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail("expected a refusal mentioning: {$needle}");
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function test_an_organization_survives_the_move_with_matching_counts_and_checksums(): void
    {
        $m = $this->export();
        $this->assertSame(Portability::FORMAT, $m['format']);
        $this->assertSame('professional', $m['plan_code']);
        $this->assertSame(2, $m['tables']['patients']['rows']);
        $this->assertSame(1, count($m['files']));

        $report = $this->importOnTarget();

        $this->assertSame($m['tables']['patients']['rows'], $report['tables']['patients']);
        $this->assertTrue($report['audit_chain']['valid']);
        $this->assertSame(1, $report['files']);
        $this->onTarget(function () use ($m) {
            // Same data, proven independently of the importer's own check.
            // The import adds its own audit entries after the data, so the exported entries are compared by id and the chain as a whole is verified.
            $ids = array_column(iterator_to_array(Portability::readLines($this->dir.'/data/audit_logs.ndjson')), 'id');
            $this->assertSame($m['tables']['audit_logs'], Portability::checksum(DB::table('audit_logs')->whereIn('id', $ids)->cursor()));
            $this->assertGreaterThan(count($ids), DB::table('audit_logs')->where('organization_id', $this->org->id)->count());
            foreach (['patients', 'facilities', 'organization_memberships', 'patient_documents'] as $t) {
                $this->assertSame($m['tables'][$t], Portability::checksum(DB::table($t)->where('organization_id', $this->org->id)->cursor()), $t);
            }
            $this->assertSame(0, DB::table('patients')->where('organization_id', $this->other->id)->count());
            $this->assertNull(DB::table('organizations')->where('id', $this->org->id)->value('deployment_instance_id'));
            $this->assertSame('professional', app(Entitlements::class)->resolve($this->org)['plan']);
            $this->assertTrue(Organization::query()->findOrFail($this->org->id)->hasModule('patients'));
        });
    }

    public function test_nothing_of_another_organization_is_exported(): void
    {
        $this->export();
        $all = '';
        foreach (glob($this->dir.'/data/*.ndjson') as $f) {
            $all .= file_get_contents($f);
        }
        $this->assertStringNotContainsString($this->other->id, $all);
        $this->assertStringNotContainsString('Neighbour', $all);
        $this->assertFileDoesNotExist($this->dir.'/data/tenant_domains.ndjson');
        $this->assertFileDoesNotExist($this->dir.'/data/integration_connections.ndjson');
    }

    public function test_accounts_come_without_passwords_and_with_their_roles(): void
    {
        $this->export();
        $users = file_get_contents($this->dir.'/data/users.ndjson');
        $this->assertStringNotContainsString('password', $users);
        $this->assertStringNotContainsString('remember_token', $users);
        $this->assertStringNotContainsString($this->other->id, $users);

        $this->importOnTarget();
        $this->onTarget(function () {
            $user = User::query()->findOrFail($this->admin->id);
            $this->assertFalse(\Illuminate\Support\Facades\Hash::check(self::PASSWORD, $user->password), 'the old password must not work on the new deployment');
            $this->assertSame($this->admin->email, $user->email);
            $registrar = app(PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($this->org->id);
            $this->assertTrue($user->fresh()->hasRole('Hospital Administrator'));
        });
    }

    public function test_attachments_are_restored_byte_for_byte(): void
    {
        $m = $this->export();
        Storage::disk('local')->deleteDirectory('patients');
        $this->importOnTarget();
        $path = array_key_first($m['files']);
        $this->assertSame('PDF-BYTES-ONE', Storage::disk('local')->get($path));
    }

    public function test_a_changed_file_is_refused_before_anything_is_loaded(): void
    {
        $this->export();
        $file = $this->dir.'/data/patients.ndjson';
        file_put_contents($file, str_replace('Ada', 'Adz', (string) file_get_contents($file)));
        $this->refused(fn () => $this->importOnTarget(), 'patients');
        $this->onTarget(fn () => $this->assertFalse(DB::table('organizations')->where('id', $this->org->id)->exists()));
    }

    public function test_a_damaged_attachment_is_refused(): void
    {
        $m = $this->export();
        $f = $this->dir.'/files/'.array_values($m['files'])[0]['file'];
        file_put_contents($f, 'tampered');
        $this->refused(fn () => $this->importOnTarget(), 'attachment');
    }

    public function test_it_never_merges_into_an_organization_that_already_exists(): void
    {
        $this->export();
        $this->importOnTarget();
        $this->refused(fn () => $this->importOnTarget(), 'already exists');
    }

    public function test_a_different_app_key_is_refused_unless_forced(): void
    {
        $this->export();
        $original = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        try {
            $this->refused(fn () => $this->importOnTarget(), 'APP_KEY');
            $this->onTarget(fn () => $this->assertFalse(DB::table('organizations')->where('id', $this->org->id)->exists()));
        } finally {
            config(['app.key' => $original]);
        }
    }

    public function test_a_different_release_is_refused(): void
    {
        $m = $this->export();
        $m['last_migration'] = '2020_01_01_000000_an_older_release';
        file_put_contents($this->dir.'/manifest.json', json_encode($m));
        $this->refused(fn () => $this->importOnTarget(), 'schema differs');
    }

    public function test_a_dry_run_checks_but_loads_nothing(): void
    {
        $this->export();
        $r = $this->importOnTarget(['dry_run' => true]);
        $this->assertTrue($r['dry_run']);
        $this->onTarget(fn () => $this->assertFalse(DB::table('organizations')->where('id', $this->org->id)->exists()));
    }

    public function test_accounts_that_already_exist_stop_the_import(): void
    {
        $this->export();
        $this->onTarget(fn () => DB::table('users')->insert(['public_id' => (string) \Illuminate\Support\Str::ulid(), 'name' => 'Squatter', 'email' => $this->admin->email, 'password' => 'x', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]));
        $this->refused(fn () => $this->importOnTarget(), 'already exist');
        $this->onTarget(fn () => $this->assertFalse(DB::table('organizations')->where('id', $this->org->id)->exists()));
    }

    public function test_the_exporter_wants_an_empty_directory_and_a_real_organization(): void
    {
        $this->export();
        $this->refused(fn () => app(TenantExporter::class)->export($this->org->id, $this->dir), 'empty');
        $this->refused(fn () => app(TenantExporter::class)->export('01NOSUCHORGANIZATION0000000', $this->dir.'-2'), 'does not exist');
    }

    public function test_the_commands_report_success_and_failure(): void
    {
        $this->artisan('tenant:export', ['organization' => $this->org->id, 'directory' => $this->dir])->expectsOutputToContain('Exported Portable Hospital')->assertSuccessful();
        $this->artisan('tenant:export', ['organization' => $this->org->id, 'directory' => $this->dir])->expectsOutputToContain('empty')->assertFailed();
        $this->artisan('tenant:import', ['directory' => $this->dir, '--dry-run' => true])->expectsOutputToContain('already exists')->assertFailed();
    }
}
