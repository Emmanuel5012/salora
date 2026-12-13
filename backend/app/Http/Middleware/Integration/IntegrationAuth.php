<?php

namespace App\Http\Middleware\Integration;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Services\ClientAuthenticator;
use App\Modules\Integration\Services\TokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards every /integration/v1 endpoint except the token endpoint: HTTPS, request size, a valid bearer token whose connection and credential are
 * STILL valid, mutual TLS when the connection demands it, the required scope, and a per-connection rate limit. The connection it finds is the
 * only tenancy there is: nothing in the request can name another organization.
 */
class IntegrationAuth
{
    public function __construct(private readonly TokenService $tokens, private readonly ClientAuthenticator $clients) {}

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $this->assertTransport($request);
        $header = (string) $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            throw new IntegrationException('invalid_client', 'A bearer access token is required.', 401, [], ['WWW-Authenticate' => 'Bearer']);
        }
        $auth = $this->tokens->verify(substr($header, 7));
        $this->clients->checkCertificate($request, $auth['connection']);
        if ($scope !== null && ! in_array($scope, $auth['scopes'], true)) {
            throw new IntegrationException('invalid_scope', "This operation needs the {$scope} scope.", 403);
        }
        $request->attributes->set('integration.connection', $auth['connection']);
        $request->attributes->set('integration.scopes', $auth['scopes']);

        $limit = (int) config('salora.integration.rate_limit_per_minute', 300);
        $key = 'integration:'.$auth['connection']->id.':'.($request->isMethodSafe() ? 'read' : 'write');
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $wait = RateLimiter::availableIn($key);
            throw new IntegrationException('rate_limited', 'Too many requests.', 429, [], ['Retry-After' => (string) $wait, 'RateLimit-Limit' => (string) $limit, 'RateLimit-Remaining' => '0', 'RateLimit-Reset' => (string) $wait]);
        }
        RateLimiter::hit($key, 60);
        $response = $next($request);
        $response->headers->add(['RateLimit-Limit' => (string) $limit, 'RateLimit-Remaining' => (string) RateLimiter::remaining($key, $limit), 'RateLimit-Reset' => (string) RateLimiter::availableIn($key)]);

        return $response;
    }

    private function assertTransport(Request $request): void
    {
        if (config('salora.integration.require_https') && ! $request->isSecure()) {
            throw new IntegrationException('https_required', 'The integration API is served over HTTPS only.', 400);
        }
        if ((int) $request->header('Content-Length', 0) > (int) config('salora.integration.max_body_bytes', 1048576) || strlen($request->getContent()) > (int) config('salora.integration.max_body_bytes', 1048576)) {
            throw new IntegrationException('payload_too_large', 'The request body is too large.', 413);
        }
    }
}
