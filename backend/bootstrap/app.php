<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\RequirePlatformPermission;
use App\Http\Middleware\ResolveTenant;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Inventory\Exceptions\InventoryException;
use App\Modules\Laboratory\Exceptions\LabException;
use App\Modules\Pharmacy\Exceptions\PharmacyException;
use App\Modules\Radiology\Exceptions\ImagingException;
use App\Modules\Scheduling\Exceptions\SchedulingException;
use App\Support\Tenancy\TenantViolation;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // The integration gateway lives at /integration/v1 (not under /api), and only where the central role runs.
            if (\App\Support\Deployment\Roles::central()) {
                \Illuminate\Support\Facades\Route::middleware('api')->prefix('integration')->group(base_path('routes/integration.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First of all: with host enforcement on, an address that is not ours or an active customer domain is a 404 before anything else runs.
        $middleware->prepend(\App\Http\Middleware\EnforceKnownHost::class);
        $middleware->api(prepend: [AssignRequestId::class, \App\Http\Middleware\SecurityHeaders::class]);
        // Behind a load balancer the client address (used by every rate limit) comes from X-Forwarded-For, but only from proxies we trust.
        // Set TRUSTED_PROXIES to a comma-separated list of proxy IPs/CIDRs (or '*' only when the proxy is the sole way in). Unset = trust none.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'patient' => \App\Http\Middleware\EnsurePatientAccount::class,
            'platform' => RequirePlatformPermission::class,
            'module' => EnsureModuleEnabled::class,
            'sync.device' => \App\Http\Middleware\EnsureSyncDevice::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'printable' => \App\Http\Middleware\PrintableDocument::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'integration/*') || $request->expectsJson());

        $envelope = fn (string $code, string $message, int $status, array $details = []) => response()->json(['error' => array_filter([
            'code' => $code, 'message' => $message, 'details' => $details ?: null,
        ], fn ($v) => $v !== null)], $status);

        $exceptions->render(function (ValidationException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope('validation_failed', 'The given data was invalid.', 422, $e->errors());
            }
        });
        $exceptions->render(function (LabException|ImagingException|InventoryException|PharmacyException|\App\Modules\Finance\Exceptions\FinanceException|\App\Modules\Operations\Exceptions\OperationsException|\App\Modules\Marketplace\Exceptions\MarketplaceException|\App\Modules\Sync\SyncException|\App\Modules\Platform\Domains\DomainException|\App\Modules\Platform\Demo\DemoException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope($e->errorCode, $e->getMessage(), $e->status, $e->details);
            }
        });
        $exceptions->render(function (\App\Modules\Integration\IntegrationException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope($e->errorCode, $e->getMessage(), $e->status, $e->details)->withHeaders($e->headers);
            }
        });
        $exceptions->render(function (ClinicalException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope($e->errorCode, $e->getMessage(), $e->status, $e->details);
            }
        });
        $exceptions->render(function (SchedulingException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope($e->errorCode, $e->getMessage(), $e->status);
            }
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope('unauthenticated', 'Authentication required.', 401);
            }
        });
        $exceptions->render(function (AuthorizationException|AccessDeniedHttpException|TenantViolation $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope('forbidden', 'You are not authorized to perform this action.', 403);
            }
        });
        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope('not_found', 'The requested resource was not found.', 404);
            }
        });
        $exceptions->render(function (TooManyRequestsHttpException $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope('rate_limited', 'Too many requests.', 429);
            }
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($envelope) {
            if ($request->is('api/*', 'integration/*')) {
                return $envelope('http_error', $e->getMessage() ?: 'Request failed.', $e->getStatusCode());
            }
        });
    })->create();
