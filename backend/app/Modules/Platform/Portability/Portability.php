<?php

namespace App\Modules\Platform\Portability;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Shared rules of the tenant export format (documentation/DEPLOYMENT_ARCHITECTURE.md section 11). */
final class Portability
{
    public const FORMAT = 1;

    /**
     * Tables with an organization_id that are deliberately NOT exported, and why. Each is re-created on the new deployment instead:
     * connections and published profiles belong to the hub; domains must be proved again at the new address; device sync state is bound to devices that enrol again;
     * support grants are time-limited; modules and subscription follow the package chosen there; roles are rebuilt from the role templates and re-assigned by name.
     */
    public const EXCLUDED = [
        'integration_connections', 'provider_public_profiles', 'tenant_domains', 'sync_devices', 'sync_changes', 'sync_conflicts', 'sync_mutations', 'sync_state',
        'access_grants', 'subscriptions', 'organization_modules', 'roles', 'model_has_roles', 'model_has_permissions',
        'marketplace_profiles', 'marketplace_providers', 'marketplace_services', 'marketplace_medicines', 'booking_requests',
        'booking_payments', 'patient_account_links',   // patient accounts live with the marketplace, not with one hospital
        'subscription_invoices',   // what the platform bills this organization is the platform's own record, not part of the hospital's data
    ];

    /** @return list<string> the organization-scoped tables to export, sorted */
    public static function tables(): array
    {
        $out = [];
        foreach (Schema::getTables() as $t) {
            $name = $t['name'];
            if (! in_array($name, self::EXCLUDED, true) && Schema::hasColumn($name, 'organization_id')) {
                $out[] = $name;
            }
        }
        sort($out);

        return $out;
    }

    /** Values are compared as text, with numeric spellings made equal ("12.50" and 12.5), so the same data gives the same checksum on SQLite and MySQL. Never used to change stored data. */
    public static function canonical(array $row): string
    {
        $norm = [];
        foreach ($row as $k => $v) {
            if ($v === null) {
                $norm[$k] = null;
            } elseif (is_bool($v)) {
                $norm[$k] = $v ? '1' : '0';
            } elseif (is_int($v) || is_float($v)) {
                $norm[$k] = self::num((string) $v);
            } else {
                $s = (string) $v;
                $norm[$k] = preg_match('/^-?\d+\.\d+$/', $s) ? self::num($s) : $s;
            }
        }
        ksort($norm);

        return json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function num(string $s): string
    {
        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    /** Order-independent checksum of a set of rows. @param iterable<array<string, mixed>> $rows @return array{rows:int, sha256:string} */
    public static function checksum(iterable $rows): array
    {
        $hashes = [];
        foreach ($rows as $r) {
            $hashes[] = hash('sha256', self::canonical((array) $r));
        }
        sort($hashes);

        return ['rows' => count($hashes), 'sha256' => hash('sha256', implode("\n", $hashes))];
    }

    public static function keyFingerprint(): string
    {
        return substr(hash('sha256', (string) config('app.key')), 0, 16);
    }

    public static function latestMigration(): ?string
    {
        return \Illuminate\Support\Facades\DB::table('migrations')->orderByDesc('id')->value('migration');
    }

    /** @return list<array<string, mixed>> */
    public static function readLines(string $file): iterable
    {
        $h = fopen($file, 'rb') ?: throw new RuntimeException("Cannot read {$file}");
        try {
            while (($line = fgets($h)) !== false) {
                $line = trim($line);
                if ($line !== '') {
                    yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        } finally {
            fclose($h);
        }
    }
}
