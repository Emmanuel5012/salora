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
        // The domain registry's collaborators. Tests replace the resolver and the certificate checker with fakes.
        $this->app->bind(\App\Modules\Platform\Domains\DnsResolver::class, \App\Modules\Platform\Domains\SystemDnsResolver::class);
        $this->app->bind(\App\Modules\Platform\Domains\CertificateChecker::class, fn () => new \App\Modules\Platform\Domains\TlsCertificateChecker(caFile: config('salora.domains.certificate_ca_file')));
        $this->app->singleton(\App\Modules\Platform\Domains\HostDirectory::class);
        $this->app->singleton(\App\Modules\Integration\Services\InProcessTransport::class);
    }

    public function boot(): void
    {
        // Each module keeps its migrations next to its code.
        foreach (glob(app_path('Modules/*/Database/Migrations'), GLOB_ONLYDIR) ?: [] as $path) {
            $this->loadMigrationsFrom($path);
        }

        // An online booking follows its appointment, whichever screen or job changes it.
        \App\Modules\Scheduling\Models\Appointment::updated(fn ($appointment) => app(\App\Modules\PatientPortal\Services\SlotBookingService::class)->followAppointment($appointment));

        if ($this->app->runningInConsole()) {
            $this->commands([VerifyAuditChains::class, CreatePlatformAdmin::class, ImportDiagnoses::class, \App\Modules\Marketplace\Console\MaintainBookingRequests::class, \App\Modules\Marketplace\Console\RefreshMedicineAvailability::class, \App\Console\Commands\Preflight::class, \App\Console\Commands\SeedDemo::class, \App\Modules\Sync\Console\PruneChanges::class, \App\Modules\Platform\Console\DomainUpkeep::class, \App\Modules\Platform\Console\TenantExport::class, \App\Modules\Platform\Console\BillSubscriptions::class, \App\Modules\Platform\Console\ExpireDemos::class, \App\Modules\Platform\Console\TenantImport::class, \App\Modules\Integration\Console\IntegrationUpkeep::class, \App\Modules\Integration\Console\ConnectorRun::class, \App\Modules\Integration\Console\ConnectorPublish::class, \App\Modules\Integration\Console\ConnectorDecide::class, \App\Modules\Operations\Console\AccrueBedDays::class, \App\Modules\Communication\Console\DispatchMessages::class, \App\Modules\PatientPortal\Console\ExpireBookings::class, \App\Modules\PatientPortal\Console\FindLatePayments::class]);
        }

        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('auth|'.$request->ip().'|'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(60)->by('auth-ip|'.$request->ip()),
        ]);
        // Asking for a code sends an email: few per address and few per network, so nobody can flood an inbox or probe for accounts.
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perHour(5)->by('pwf|'.mb_strtolower((string) $request->input('email'))),
            Limit::perHour(20)->by('pwf-ip|'.$request->ip()),
        ]);
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by('api|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('patient-api', fn (Request $request) => Limit::perMinute(120)->by('patient|'.($request->user('patient')?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('patient-register', fn (Request $request) => [Limit::perHour((int) config('salora.patient_portal.registrations_per_hour', 10))->by('patient-reg|'.$request->ip())]);
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by('public|'.$request->ip()));
        // Suggestions while typing have their own allowance, so typing never uses up the one for real searches.
        RateLimiter::for('public-suggest', fn (Request $request) => Limit::perMinute(120)->by('suggest|'.$request->ip()));
        RateLimiter::for('public-booking', fn (Request $request) => [Limit::perHour((int) config('salora.marketplace.booking_rate_per_hour', 5))->by('booking|'.$request->ip()), Limit::perMinute((int) config('salora.marketplace.booking_rate_per_minute', 2))->by('booking-min|'.$request->ip())]);
        RateLimiter::for('public-lookup', fn (Request $request) => Limit::perMinute((int) config('salora.marketplace.lookup_rate_per_minute', 10))->by('lookup|'.$request->ip()));
    }
}
