<?php

namespace App\Modules\Platform\Portability;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Services\OrganizationProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Loads an export into an EMPTY deployment (one that has run the same release's migrations and seeders and does not know this organization).
 * Everything is checked before anything is written, loaded in one transaction, and compared again (row counts and checksums per table) before it is committed.
 * It never merges into an existing organization.
 */
class TenantImporter
{
    public function __construct(private readonly TenantContext $tenant, private readonly OrganizationProvisioner $provisioner, private readonly RoleTemplateSync $roles, private readonly AuditLogger $audit) {}

    /**
     * @param  array{allow_different_key?: bool, plan?: string|null, dry_run?: bool}  $options
     * @return array<string, mixed> a report
     */
    public function import(string $dir, array $options = []): array
    {
        $m = $this->manifest($dir);
        $this->preflight($m, $dir, $options);
        $orgId = $m['organization']['id'];
        $report = ['organization_id' => $orgId, 'tables' => [], 'warnings' => [], 'skipped_roles' => [], 'dry_run' => (bool) ($options['dry_run'] ?? false)];
        if ($report['dry_run']) {
            $report['tables'] = array_map(fn ($t) => $t['rows'], $m['tables']);

            return $report;
        }

        $driver = DB::connection()->getDriverName();
        $driver === 'sqlite' ? DB::statement('PRAGMA foreign_keys = OFF') : DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            DB::beginTransaction();
            try {
                $this->load($m, $dir);
                $report['warnings'] = $this->verify($m, $orgId);
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } finally {
            $driver === 'sqlite' ? DB::statement('PRAGMA foreign_keys = ON') : DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $report['tables'] = array_map(fn ($t) => $t['rows'], $m['tables']);

        $report['skipped_roles'] = $this->rebuildAccess($m, $dir, $options['plan'] ?? null);
        $report['files'] = $this->restoreFiles($m, $dir);
        $this->audit->record('tenant.imported', ['organization_id' => $orgId, 'entity_type' => 'organization', 'entity_id' => $orgId, 'changes' => ['source_model' => $m['source_model'], 'exported_at' => $m['exported_at'], 'rows' => array_sum($report['tables'])]]);
        $report['audit_chain'] = $this->audit->verify($orgId);

        return $report;
    }

    /** @return array<string, mixed> */
    private function manifest(string $dir): array
    {
        $file = $dir.'/manifest.json';
        is_file($file) || throw new RuntimeException('This directory has no manifest.json: it is not an export.');
        $m = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        ($m['format'] ?? null) === Portability::FORMAT || throw new RuntimeException('This export has a format this release cannot read.');

        return $m;
    }

    private function preflight(array $m, string $dir, array $options): void
    {
        if (($m['app_key_fingerprint'] ?? '') !== Portability::keyFingerprint() && ! ($options['allow_different_key'] ?? false)) {
            throw new RuntimeException('APP_KEY differs from the source. Encrypted fields (patient details, lookups) would be unreadable. Use the same APP_KEY, or pass --allow-different-key only if you know why.');
        }
        if (($m['last_migration'] ?? null) !== Portability::latestMigration()) {
            throw new RuntimeException('The database schema differs from the source ('.($m['last_migration'] ?? '?').' there, '.(Portability::latestMigration() ?? '?').' here). Run the same release on both sides.');
        }
        $orgId = $m['organization']['id'];
        DB::table('organizations')->where('id', $orgId)->exists() && throw new RuntimeException('This organization already exists here. Import only loads into a deployment that does not know it.');
        DB::table('organizations')->where('slug', $m['organization']['slug'])->exists() && throw new RuntimeException('Another organization here already uses that slug.');

        foreach ($m['tables'] as $name => $expected) {
            $file = "{$dir}/data/{$name}.ndjson";
            is_file($file) || throw new RuntimeException("The export is missing {$name}.");
            in_array($name, ['role_assignments'], true) || Schema::hasTable($name) || throw new RuntimeException("This database has no table {$name}.");
            $actual = Portability::checksum(Portability::readLines($file));
            if ($actual !== $expected) {
                throw new RuntimeException("The export file for {$name} does not match its manifest (changed or damaged). Nothing was loaded.");
            }
        }
        foreach ($m['files'] as $path => $f) {
            is_file("{$dir}/files/{$f['file']}") && hash_file('sha256', "{$dir}/files/{$f['file']}") === $f['sha256'] || throw new RuntimeException("The attachment {$path} is missing or damaged. Nothing was loaded.");
        }
        $emails = [];
        $ids = [];
        $pub = [];
        foreach (Portability::readLines("{$dir}/data/users.ndjson") as $u) {
            $emails[] = $u['email'];
            $ids[] = $u['id'];
            $pub[] = $u['public_id'];
        }
        if ($emails && (DB::table('users')->whereIn('email', $emails)->exists() || DB::table('users')->whereIn('id', $ids)->exists() || DB::table('users')->whereIn('public_id', $pub)->exists())) {
            throw new RuntimeException('Some member accounts (by id or email) already exist here. Import into a fresh deployment.');
        }
    }

    private function load(array $m, string $dir): void
    {
        foreach (Portability::readLines("{$dir}/data/organizations.ndjson") as $row) {
            $row['deployment_instance_id'] = null;                      // the new deployment's operator assigns it
            DB::table('organizations')->insert($row);
        }
        foreach (Portability::readLines("{$dir}/data/users.ndjson") as $u) {
            DB::table('users')->insert($u + ['password' => Hash::make(Str::random(48)), 'is_platform_staff' => false, 'platform_role' => null]);
        }
        foreach (array_keys($m['tables']) as $table) {
            if (in_array($table, ['organizations', 'users', 'role_assignments'], true)) {
                continue;
            }
            $chunk = [];
            foreach (Portability::readLines("{$dir}/data/{$table}.ndjson") as $row) {
                $chunk[] = $row;
                if (count($chunk) >= 200) {
                    DB::table($table)->insert($chunk);
                    $chunk = [];
                }
            }
            $chunk && DB::table($table)->insert($chunk);
        }
    }

    /** Compares what is now in the database with the manifest; returns warnings, throws on a mismatch or a broken link between imported rows. */
    private function verify(array $m, string $orgId): array
    {
        foreach ($m['tables'] as $table => $expected) {
            if ($table === 'role_assignments') {
                continue;
            }
            $q = match ($table) {
                'organizations' => DB::table('organizations')->where('id', $orgId),
                'users' => DB::table('users')->whereIn('id', DB::table('organization_memberships')->where('organization_id', $orgId)->select('user_id'))->select(['id', 'public_id', 'name', 'email', 'email_verified_at', 'phone', 'status', 'created_at', 'updated_at', 'deleted_at']),
                default => DB::table($table)->where('organization_id', $orgId),
            };
            if ($table === 'organizations') {
                continue;                                               // one field was changed on purpose (deployment_instance_id)
            }
            if (Portability::checksum($q->cursor()) !== $expected) {
                throw new RuntimeException("After loading, {$table} does not match the export. Nothing was kept.");
            }
        }
        $imported = array_keys($m['tables']);
        $warnings = [];
        foreach ($imported as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'organization_id')) {
                continue;
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                $n = $this->dangling($table, $fk, $orgId);
                if ($n === 0) {
                    continue;
                }
                if (in_array($fk['foreign_table'], $imported, true)) {
                    throw new RuntimeException("{$n} rows in {$table} point at missing rows in {$fk['foreign_table']}. Nothing was kept.");
                }
                $warnings[] = "{$n} rows in {$table} refer to {$fk['foreign_table']} rows that are not part of this organization (for example accounts of platform staff).";
            }
        }

        return $warnings;
    }

    private function dangling(string $table, array $fk, string $orgId): int
    {
        $q = DB::table("{$table} as c")->leftJoin("{$fk['foreign_table']} as p", function ($j) use ($fk) {
            foreach ($fk['columns'] as $i => $col) {
                $j->on("c.{$col}", '=', 'p.'.$fk['foreign_columns'][$i]);
            }
        })->where('c.organization_id', $orgId)->whereNull('p.'.$fk['foreign_columns'][0]);
        foreach ($fk['columns'] as $col) {
            $q->whereNotNull("c.{$col}");
        }

        return $q->count();
    }

    /** Roles come from the role templates of THIS release and are assigned again by name. @return list<string> assignments that could not be made */
    private function rebuildAccess(array $m, string $dir, ?string $planOverride): array
    {
        $orgId = $m['organization']['id'];
        $this->roles->syncForOrganization($orgId);
        $skipped = [];
        foreach (Portability::readLines("{$dir}/data/role_assignments.ndjson") as $a) {
            try {
                $this->roles->assign(User::query()->findOrFail($a['user_id']), $orgId, $a['role_name']);
            } catch (\Throwable) {
                $skipped[] = "user {$a['user_id']}: {$a['role_name']}";
            }
        }
        $plan = SubscriptionPlan::query()->where('code', $planOverride ?? $m['plan_code'] ?? 'starter')->first() ?? SubscriptionPlan::query()->where('code', 'starter')->first();
        if ($plan) {
            $this->tenant->runAs($orgId, function () use ($orgId, $plan) {
                $sub = new Subscription(['plan_id' => $plan->id, 'status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
                $sub->setAttribute('organization_id', $orgId);
                $sub->save();
            });
            $this->provisioner->enableModules(Organization::query()->findOrFail($orgId), array_merge(config('salora.core_modules'), $plan->included_modules ?? []), 'plan');
        }

        return $skipped;
    }

    private function restoreFiles(array $m, string $dir): int
    {
        $disk = Storage::disk('local');
        foreach ($m['files'] as $path => $f) {
            $in = fopen("{$dir}/files/{$f['file']}", 'rb');
            $disk->writeStream($path, $in);
            fclose($in);
        }

        return count($m['files']);
    }
}
