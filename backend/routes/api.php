<?php

use App\Http\Controllers\Api\V1\AccessGrantController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\FacilityController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\Platform\PlatformOrganizationController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\PatientController;
use App\Http\Controllers\Api\V1\PatientDocumentController;
use App\Http\Controllers\Api\V1\PatientRecordController;
use App\Http\Controllers\Api\V1\QueueController;
use App\Http\Controllers\Api\V1\ScheduleController;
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


                // ---- Phase 2: patients (module: patients) ----
                Route::middleware('module:patients')->group(function () {
                    Route::get('patients', [PatientController::class, 'index']);
                    Route::post('patients', [PatientController::class, 'store']);
                    Route::get('patients/{id}', [PatientController::class, 'show']);
                    Route::patch('patients/{id}', [PatientController::class, 'update']);
                    Route::post('patients/{id}/merge', [PatientController::class, 'merge']);
                    Route::get('patients/{id}/appointments', [PatientController::class, 'appointments'])->middleware('module:scheduling');

                    Route::get('patients/{id}/medical-history', [PatientRecordController::class, 'history']);
                    Route::post('patients/{id}/allergies', [PatientRecordController::class, 'addAllergy']);
                    Route::post('patients/{id}/conditions', [PatientRecordController::class, 'addCondition']);
                    Route::post('patients/{id}/alerts', [PatientRecordController::class, 'addAlert']);
                    Route::post('patients/{id}/alerts/{alertId}/resolve', [PatientRecordController::class, 'resolveAlert']);
                    Route::post('patients/{id}/contacts', [PatientRecordController::class, 'addContact']);
                    Route::post('patients/{id}/addresses', [PatientRecordController::class, 'addAddress']);
                    Route::post('patients/{id}/guardians', [PatientRecordController::class, 'addGuardian']);
                    Route::post('patients/{id}/consents', [PatientRecordController::class, 'recordConsent']);
                    Route::post('patients/{id}/consents/{consentId}/revoke', [PatientRecordController::class, 'revokeConsent']);

                    Route::get('patients/{id}/documents', [PatientDocumentController::class, 'index']);
                    Route::post('patients/{id}/documents', [PatientDocumentController::class, 'store']);
                    Route::get('patients/{id}/documents/{documentId}', [PatientDocumentController::class, 'download']);
                });

                // ---- Phase 2: appointments and queues (module: scheduling) ----
                Route::middleware(['module:scheduling', 'module:patients'])->group(function () {
                    Route::get('doctor-schedules', [ScheduleController::class, 'index']);
                    Route::post('doctor-schedules', [ScheduleController::class, 'store']);
                    Route::post('doctor-schedules/{id}/generate-slots', [ScheduleController::class, 'generate']);
                    Route::get('slots', [ScheduleController::class, 'slots']);

                    Route::get('appointments', [AppointmentController::class, 'index']);
                    Route::post('appointments', [AppointmentController::class, 'store']);
                    Route::get('appointments/{id}', [AppointmentController::class, 'show']);
                    Route::post('appointments/{id}/confirm', [AppointmentController::class, 'confirm']);
                    Route::post('appointments/{id}/reschedule', [AppointmentController::class, 'reschedule']);
                    Route::post('appointments/{id}/cancel', [AppointmentController::class, 'cancel']);
                    Route::post('appointments/{id}/no-show', [AppointmentController::class, 'noShow']);
                    Route::post('appointments/{id}/check-in', [AppointmentController::class, 'checkIn']);

                    Route::get('queues', [QueueController::class, 'index']);
                    Route::post('queues', [QueueController::class, 'store']);
                    Route::get('queues/{id}', [QueueController::class, 'show']);
                    Route::post('queues/{id}/walk-in', [QueueController::class, 'walkIn']);
                    Route::post('queue-entries/{id}/{action}', [QueueController::class, 'advance']);

                    Route::get('waiting-list', [QueueController::class, 'waitlist']);
                    Route::post('waiting-list', [QueueController::class, 'addToWaitlist']);
                    Route::delete('waiting-list/{id}', [QueueController::class, 'removeFromWaitlist']);
                });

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
