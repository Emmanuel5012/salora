<?php

use App\Http\Controllers\Api\V1\AccessGrantController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\FacilityController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\Platform\PlatformOrganizationController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', fn () => response()->json(['data' => ['status' => 'ok']]));

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        // A token issued before MFA is completed may do exactly one thing: verify MFA.
        Route::post('auth/mfa/verify', [MfaController::class, 'verify'])->middleware(['throttle:auth', 'abilities:mfa-pending']);

        Route::middleware('abilities:full')->group(function () {
            Route::post('auth/logout', [AuthController::class, 'logout']);
            Route::post('auth/refresh', [AuthController::class, 'refresh']);
            Route::get('auth/me', [AuthController::class, 'me']);
            Route::get('auth/sessions', [AuthController::class, 'sessions']);
            Route::delete('auth/sessions/{id}', [AuthController::class, 'revokeSession'])->whereNumber('id');
            Route::post('auth/mfa/enroll', [MfaController::class, 'enroll']);
            Route::post('auth/mfa/confirm', [MfaController::class, 'confirm']);
            Route::delete('auth/mfa', [MfaController::class, 'disable']);

            // ---- Platform administration (separate from tenant access; never grants clinical data) ----
            Route::prefix('platform')->group(function () {
                Route::get('organizations', [PlatformOrganizationController::class, 'index'])->middleware('platform:platform.organizations.view');
                Route::get('organizations/{id}', [PlatformOrganizationController::class, 'show'])->middleware('platform:platform.organizations.view');
                Route::post('organizations', [PlatformOrganizationController::class, 'store'])->middleware('platform:platform.organizations.manage');
                Route::patch('organizations/{id}/status', [PlatformOrganizationController::class, 'updateStatus'])->middleware('platform:platform.organizations.manage');
                Route::post('organizations/{id}/subscription', [PlatformOrganizationController::class, 'subscribe'])->middleware('platform:platform.subscriptions.manage');
                Route::put('organizations/{id}/modules/{code}', [PlatformOrganizationController::class, 'toggleModule'])->middleware('platform:platform.modules.manage');
                Route::post('organizations/{id}/access-requests', [PlatformOrganizationController::class, 'requestAccess'])->middleware('platform:platform.access_grants.request');
                Route::get('plans', [PlatformOrganizationController::class, 'plans'])->middleware('platform:platform.organizations.view');
            });

            // ---- Tenant-scoped API: tenant comes from the authenticated membership ----
            Route::middleware('tenant')->group(function () {
                Route::get('organization', [OrganizationController::class, 'show']);
                Route::patch('organization', [OrganizationController::class, 'update']);
                Route::get('organization/subscription', [OrganizationController::class, 'subscription']);

                Route::get('facilities', [FacilityController::class, 'index']);
                Route::post('facilities', [FacilityController::class, 'store']);
                Route::get('facilities/{id}', [FacilityController::class, 'show']);
                Route::patch('facilities/{id}', [FacilityController::class, 'update']);

                Route::get('departments', [DepartmentController::class, 'index']);
                Route::post('departments', [DepartmentController::class, 'store']);
                Route::get('departments/{id}', [DepartmentController::class, 'show']);
                Route::patch('departments/{id}', [DepartmentController::class, 'update']);

                Route::get('roles', [UserController::class, 'roles']);
                Route::get('users', [UserController::class, 'index']);
                Route::post('users', [UserController::class, 'store']);
                Route::patch('users/{membershipId}', [UserController::class, 'update']);

                Route::get('audit-logs', [AuditLogController::class, 'index']);

                Route::get('access-grants', [AccessGrantController::class, 'index']);
                Route::post('break-glass', [AccessGrantController::class, 'breakGlass']);
                Route::post('access-grants/{id}/approve', [AccessGrantController::class, 'approve']);
                Route::post('access-grants/{id}/revoke', [AccessGrantController::class, 'revoke']);
                Route::post('access-grants/{id}/review', [AccessGrantController::class, 'review']);
            });
        });
    });
});
