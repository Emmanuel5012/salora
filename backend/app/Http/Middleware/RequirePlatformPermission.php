<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gate for platform-administration endpoints. Platform roles never imply tenant (clinical) access. */
class RequirePlatformPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_platform_staff) {
            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Platform access required.']], 403);
        }

        foreach ($permissions as $permission) {
            if (! $user->hasPlatformPermission($permission)) {
                return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Insufficient platform permissions.']], 403);
            }
        }

        return $next($request);
    }
}
