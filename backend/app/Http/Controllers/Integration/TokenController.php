<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Services\ClientAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** POST /integration/v1/oauth/token: OAuth 2.0 client credentials (secret or signed assertion). No refresh token exists. */
class TokenController extends Controller
{
    public function token(Request $request, ClientAuthenticator $clients): JsonResponse
    {
        if (config('salora.integration.require_https') && ! $request->isSecure()) {
            throw new IntegrationException('https_required', 'The integration API is served over HTTPS only.', 400);
        }
        $limit = (int) config('salora.integration.token_rate_limit_per_minute', 20);
        $key = 'integration-token:'.$request->ip().':'.hash('sha256', (string) $request->input('client_id'));
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw new IntegrationException('rate_limited', 'Too many token requests.', 429, [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        $issued = $clients->issueToken($request);

        return response()->json(['access_token' => $issued['token'], 'token_type' => 'Bearer', 'expires_in' => $issued['expires_in'], 'scope' => $issued['scope']], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
