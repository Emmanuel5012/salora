<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Blocks routes of modules the organization has not subscribed to. Use after `tenant`. */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $organization = $request->attributes->get('organization');

        if (! $organization || ! $organization->hasModule($module)) {
            return response()->json(['error' => [
                'code' => 'module_not_enabled',
                'message' => "The '{$module}' module is not enabled for this organization.",
            ]], 403);
        }

        return $next($request);
    }
}
