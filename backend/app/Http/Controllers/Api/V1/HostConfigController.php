<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Domains\HostDirectory;
use App\Modules\Platform\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What a front end needs to dress a page for the domain it was reached on (name, colour, logo). It is PRESENTATION ONLY: it grants nothing,
 * names no internal ids, and signing in still decides what anyone may do. An unknown, inactive or removed host is a 404.
 */
class HostConfigController extends Controller
{
    public function show(Request $request, HostDirectory $directory): JsonResponse
    {
        $domain = $request->attributes->get('host_domain') ?? $directory->active(mb_strtolower($request->getHost()));
        if (! $domain) {
            return response()->json(['error' => ['code' => 'host_not_recognized', 'message' => 'This address is not served by this platform.']], 404);
        }
        $org = Organization::query()->find($domain['organization_id']);
        if (! $org || ! $org->isOperational()) {
            return response()->json(['error' => ['code' => 'host_not_recognized', 'message' => 'This address is not served by this platform.']], 404);
        }
        $branding = json_decode((string) DB::table('organization_settings')->where('organization_id', $org->id)->where('key', 'branding')->value('value'), true) ?: [];

        return response()->json(['data' => [
            'organization' => ['name' => $org->name],
            'branding' => ['display_name' => $branding['display_name'] ?? $org->name, 'primary_color' => $branding['primary_color'] ?? null, 'logo_url' => $branding['logo_url'] ?? null],
            'domain' => ['hostname' => $domain['hostname'], 'purpose' => $domain['purpose']],
        ]]);
    }
}
