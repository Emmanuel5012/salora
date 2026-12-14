<?php

namespace App\Modules\Platform\Portability;

use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Writes one organization's data to a directory: one JSON-lines file per table, the member accounts without passwords, role names, attachments,
 * and a manifest with row counts and checksums. Read-only against the database. The directory is unencrypted: protect it like the database.
 */
class TenantExporter
{
    /** @return array<string, mixed> the manifest */
    public function export(string $organizationId, string $dir): array
    {
        $org = DB::table('organizations')->where('id', $organizationId)->first() ?? throw new RuntimeException('That organization does not exist.');
        if (is_dir($dir) && count(array_diff(scandir($dir) ?: [], ['.', '..'])) > 0) {
            throw new RuntimeException('The export directory must be empty.');
        }
        foreach (['', '/data', '/files'] as $sub) {
            is_dir($dir.$sub) || mkdir($dir.$sub, 0700, true) || throw new RuntimeException("Cannot create {$dir}{$sub}");
        }

        $manifest = ['format' => Portability::FORMAT, 'exported_at' => now()->toIso8601String(), 'source_model' => config('salora.deployment.model'), 'app_key_fingerprint' => Portability::keyFingerprint(),
            'last_migration' => Portability::latestMigration(), 'organization' => ['id' => $org->id, 'name' => $org->name, 'slug' => $org->slug], 'plan_code' => $this->planCode($org->id),
            'excluded_tables' => Portability::EXCLUDED, 'tables' => [], 'files' => [], 'missing_files' => []];

        $manifest['tables']['organizations'] = $this->write($dir, 'organizations', DB::table('organizations')->where('id', $org->id)->cursor());
        $userIds = DB::table('organization_memberships')->where('organization_id', $org->id)->pluck('user_id')->all();
        // Accounts, never their passwords, MFA secrets or tokens: members set a new password after the move.
        $manifest['tables']['users'] = $this->write($dir, 'users', DB::table('users')->whereIn('id', $userIds)->select(['id', 'public_id', 'name', 'email', 'email_verified_at', 'phone', 'status', 'created_at', 'updated_at', 'deleted_at'])->cursor());
        $manifest['tables']['role_assignments'] = $this->write($dir, 'role_assignments', DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.organization_id', $org->id)->where('model_has_roles.model_type', \App\Models\User::class)->select(['model_has_roles.model_id as user_id', 'roles.name as role_name'])->cursor());

        foreach (Portability::tables() as $table) {
            $manifest['tables'][$table] = $this->write($dir, $table, DB::table($table)->where('organization_id', $org->id)->cursor());
            if (Schema::hasColumn($table, 'storage_path')) {
                $this->copyFiles($dir, $table, $org->id, $manifest);
            }
        }
        file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $manifest;
    }

    /** @return array{rows:int, sha256:string} */
    private function write(string $dir, string $name, iterable $rows): array
    {
        $h = fopen("{$dir}/data/{$name}.ndjson", 'wb') ?: throw new RuntimeException("Cannot write {$name}");
        $all = (function () use ($rows, $h) {
            foreach ($rows as $row) {
                $arr = (array) $row;
                fwrite($h, json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                yield $arr;
            }
        })();
        $sum = Portability::checksum($all);
        fclose($h);

        return $sum;
    }

    private function copyFiles(string $dir, string $table, string $orgId, array &$manifest): void
    {
        $disk = Storage::disk('local');
        foreach (DB::table($table)->where('organization_id', $orgId)->whereNotNull('storage_path')->pluck('storage_path') as $path) {
            if (! $disk->exists($path)) {
                $manifest['missing_files'][] = ['table' => $table, 'path' => $path];

                continue;
            }
            $name = hash('sha256', $path);
            $stream = $disk->readStream($path);
            $out = fopen("{$dir}/files/{$name}", 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);
            $manifest['files'][$path] = ['file' => $name, 'sha256' => hash_file('sha256', "{$dir}/files/{$name}")];
        }
    }

    private function planCode(string $orgId): ?string
    {
        $sub = Subscription::query()->withoutGlobalScopes()->where('organization_id', $orgId)->latest('created_at')->first();

        return $sub ? SubscriptionPlan::query()->whereKey($sub->plan_id)->value('code') : null;
    }
}
