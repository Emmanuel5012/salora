<?php

namespace App\Http\Middleware;

use App\Modules\Platform\Domains\HostDirectory;
use App\Modules\Platform\Domains\Hostname;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With enforcement on (SALORA_ENFORCE_HOSTS), a request is served only if its Host is one of this platform's own hosts or an ACTIVE customer
 * domain; anything else is a 404 before any application code runs. An active domain is recorded on the request as a presentation hint
 * ('host_domain'). It is NEVER used to decide what a person may access: that is decided by who is signed in (ResolveTenant).
 */
class EnforceKnownHost
{
    public function __construct(private readonly HostDirectory $directory) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('salora.deployment.enforce_hosts')) {
            return $next($request);
        }
        $host = mb_strtolower($request->getHost());
        if (Hostname::isPlatformHost($host)) {
            return $next($request);
        }
        $domain = $this->directory->active($host);
        if (! $domain) {
            return response()->json(['error' => ['code' => 'host_not_recognized', 'message' => 'This address is not served by this platform.']], 404);
        }
        $request->attributes->set('host_domain', $domain);

        return $next($request);
    }
}
