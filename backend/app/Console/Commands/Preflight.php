<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Run before and after every production deploy: `php artisan salora:preflight`. Exits non-zero on any FAIL. */
class Preflight extends Command
{
    protected $signature = 'salora:preflight {--strict : treat warnings as failures}';

    protected $description = 'Check this environment against the production checklist.';

    public function handle(): int
    {
        $prod = app()->environment('production');
        $rows = [];
        $add = function (string $level, string $what, string $why = '') use (&$rows): void {
            $rows[] = [$level, $what, $why];
        };

        $prod ? $add('PASS', 'APP_ENV is production') : $add('WARN', 'APP_ENV is not production', 'Fine for development; the remaining checks apply to production.');
        config('app.debug') ? $add($prod ? 'FAIL' : 'WARN', 'APP_DEBUG is on', 'Debug pages leak configuration and stack traces.') : $add('PASS', 'APP_DEBUG is off');
        config('app.key') ? $add('PASS', 'APP_KEY is set') : $add('FAIL', 'APP_KEY is missing', 'Encryption and blind indexes need it. Losing or rotating it makes encrypted data unreadable.');
        str_starts_with((string) config('app.url'), 'https://') ? $add('PASS', 'APP_URL uses https') : $add($prod ? 'FAIL' : 'WARN', 'APP_URL is not https');
        config('database.default') === 'sqlite' ? $add($prod ? 'FAIL' : 'WARN', 'Database is SQLite', 'Use MySQL 8 (or a managed equivalent) in production.') : $add('PASS', 'Database is '.config('database.default'));
        try {
            DB::select('select 1');
            $add('PASS', 'Database is reachable');
        } catch (\Throwable) {
            $add('FAIL', 'Database is not reachable');
        }
        in_array(config('queue.default'), ['sync', 'null'], true) ? $add('WARN', 'Queue driver is '.config('queue.default'), 'Use Redis or database so slow work does not block requests.') : $add('PASS', 'Queue driver is '.config('queue.default'));
        config('cache.default') === 'array' ? $add($prod ? 'FAIL' : 'WARN', 'Cache is "array"', 'Rate limits and locks would not be shared between processes.') : $add('PASS', 'Cache driver is '.config('cache.default'));
        env('TRUSTED_PROXIES') ? $add('PASS', 'TRUSTED_PROXIES is set') : $add('WARN', 'TRUSTED_PROXIES is empty', 'Behind a load balancer every user would share one address for rate limiting.');
        config('cors.allowed_origins') === [] ? $add('WARN', 'No CORS origins allowed', 'Browser apps on other origins will be blocked (correct if you only have mobile apps).') : $add('PASS', 'CORS origins: '.implode(', ', config('cors.allowed_origins')));
        if (config('salora.finance.gateway') === 'paystack') {
            config('salora.finance.paystack_secret') ? $add('PASS', 'Paystack key is set') : $add('FAIL', 'Paystack is enabled but PAYSTACK_SECRET_KEY is empty');
            filled(config('salora.patient_portal.site_url')) ? $add('PASS', 'Website address is set, so people return to it after paying') : $add('WARN', 'MARKETPLACE_SITE_URL is empty: after paying, people are not sent back to the website');
        } elseif (config('salora.finance.gateway')) {
            config('salora.finance.webhook_secret') ? $add('PASS', 'Payment webhook secret is set') : $add('FAIL', 'A payment gateway is enabled but FINANCE_WEBHOOK_SECRET is empty');
        } else {
            $add('PASS', 'Online payments are off');
        }
        config('mail.default') === 'log' ? $add('WARN', 'Mail goes to the log', 'No email will be delivered.') : $add('PASS', 'Mail driver is '.config('mail.default'));
        is_writable(storage_path('logs')) ? $add('PASS', 'storage/logs is writable') : $add('FAIL', 'storage/logs is not writable');

        $this->table(['', 'Check', 'Why it matters'], $rows);
        $fails = count(array_filter($rows, fn ($r) => $r[0] === 'FAIL'));
        $warns = count(array_filter($rows, fn ($r) => $r[0] === 'WARN'));
        $this->line("{$fails} failure(s), {$warns} warning(s).");

        return $fails > 0 || ($this->option('strict') && $warns > 0) ? self::FAILURE : self::SUCCESS;
    }
}
