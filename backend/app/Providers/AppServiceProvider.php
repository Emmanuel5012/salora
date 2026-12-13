<?php

namespace App\Providers;

use App\Modules\Audit\Console\VerifyAuditChains;
use App\Modules\Clinical\Console\ImportDiagnoses;
use App\Modules\Identity\Console\CreatePlatformAdmin;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    public function boot(): void
    {
        // Each module keeps its migrations next to its code.
        foreach (glob(app_path('Modules/*/Database/Migrations'), GLOB_ONLYDIR) ?: [] as $path) {
            $this->loadMigrationsFrom($path);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([VerifyAuditChains::class, CreatePlatformAdmin::class, ImportDiagnoses::class, \App\Modules\Marketplace\Console\MaintainBookingRequests::class, \App\Modules\Marketplace\Console\RefreshMedicineAvailability::class, \App\Console\Commands\Preflight::class, \App\Console\Commands\SeedDemo::class, \App\Modules\Sync\Console\PruneChanges::class]);
        }

        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('auth|'.$request->ip().'|'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(60)->by('auth-ip|'.$request->ip()),
        ]);
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by('api|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by('public|'.$request->ip()));
        RateLimiter::for('public-booking', fn (Request $request) => [Limit::perHour(5)->by('booking|'.$request->ip()), Limit::perMinute(2)->by('booking-min|'.$request->ip())]);
        RateLimiter::for('public-lookup', fn (Request $request) => Limit::perMinute(10)->by('lookup|'.$request->ip()));
    }
}
