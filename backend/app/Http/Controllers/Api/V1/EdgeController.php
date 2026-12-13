<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Domains\DomainRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The TLS edge asks this before it obtains a certificate for a hostname (on-demand TLS), so a certificate is only ever requested for a
 * domain whose ownership and routing are both verified. It proves who it is with a shared secret; it must also be reachable only from the edge.
 */
class EdgeController extends Controller
{
    public function allowed(Request $request, DomainRegistry $registry): JsonResponse
    {
        $secret = (string) config('salora.edge.shared_secret');
        if ($secret === '') {
            return response()->json(['error' => ['code' => 'edge_not_configured', 'message' => 'No edge secret is configured.']], 503);
        }
        if (! hash_equals($secret, (string) $request->header('X-Edge-Secret'))) {
            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Not allowed.']], 403);
        }
        $domain = (string) $request->query('domain', '');
        if (! $registry->edgeMayIssue($domain)) {
            return response()->json(['allowed' => false], 404);
        }

        return response()->json(['allowed' => true]);
    }
}
