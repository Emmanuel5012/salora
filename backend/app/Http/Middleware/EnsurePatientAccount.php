<?php

namespace App\Http\Middleware;

use App\Modules\PatientPortal\Models\PatientAccount;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** Second lock behind the 'patient' guard: a real patient token of an open account, and no hospital selected. */
class EnsurePatientAccount
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->clear();
        $a = $request->user('patient');
        if (! $a instanceof PatientAccount || $a->status !== 'active' || ! $a->currentAccessToken() instanceof PersonalAccessToken || ! $a->tokenCan('patient')) {
            return response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Authentication required.']], 401);
        }

        return $next($request);
    }
}
