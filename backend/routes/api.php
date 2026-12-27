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
use App\Http\Controllers\Api\V1\ClinicalNoteController;
use App\Http\Controllers\Api\V1\AdmissionController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\MarketplaceController;
use App\Http\Controllers\Api\V1\Platform\PlatformMarketplaceController;
use App\Http\Controllers\Api\V1\PublicMarketplaceController;
use App\Http\Controllers\Api\V1\EmergencyController;
use App\Http\Controllers\Api\V1\HrController;
use App\Http\Controllers\Api\V1\HrExtrasController;
use App\Http\Controllers\Api\V1\TheatreController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\FinanceExtrasController;
use App\Http\Controllers\Api\V1\FluidAssessmentController;
use App\Http\Controllers\Api\V1\FormularyController;
use App\Http\Controllers\Api\V1\InsuranceController;
use App\Http\Controllers\Api\V1\PreAuthorizationController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\ImagingController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\PharmacyController;
use App\Http\Controllers\Api\V1\ProcurementController;
use App\Http\Controllers\Api\V1\LabCatalogueController;
use App\Http\Controllers\Api\V1\LabExtrasController;
use App\Http\Controllers\Api\V1\LabRequestController;
use App\Http\Controllers\Api\V1\CommunicationController;
use App\Http\Controllers\Api\V1\DeathAftercareController;
use App\Http\Controllers\Api\V1\DeathController;
use App\Http\Controllers\Api\V1\DiagnosisController;
use App\Http\Controllers\Api\V1\EncounterController;
use App\Http\Controllers\Api\V1\MedicineChartController;
use App\Http\Controllers\Api\V1\NursingController;
use App\Http\Controllers\Api\V1\PrescriptionController;
use App\Http\Controllers\Api\V1\ReferralController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ResuscitationController;
use App\Http\Controllers\Api\V1\TheatreRecordsController;
use App\Http\Controllers\Api\V1\WardHandoverController;
use App\Http\Controllers\Api\V1\WardRoundController;
use App\Http\Controllers\Api\V1\VitalSignController;
use App\Http\Controllers\Api\V1\PatientController;
use App\Http\Controllers\Api\V1\PatientDocumentController;
use App\Http\Controllers\Api\V1\PatientRecordController;
use App\Http\Controllers\Api\V1\QueueController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\BrandingController;
use App\Http\Controllers\Api\V1\DomainController;
use App\Http\Controllers\Api\V1\Platform\PlatformDeploymentController;
use App\Http\Controllers\Api\V1\Platform\PlatformDomainController;
use App\Http\Controllers\Api\V1\Platform\PlatformIntegrationController;
use App\Http\Controllers\Api\V1\IntegrationAdminController;
use App\Http\Controllers\Api\V1\PatientAppAccessController;
use App\Http\Controllers\Api\V1\Patient\PatientAuthController;
use App\Http\Controllers\Api\V1\Patient\PatientPortalController;
use App\Support\Deployment\Roles;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', [\App\Http\Controllers\Api\V1\HealthController::class, 'live']);
    Route::get('health/ready', [\App\Http\Controllers\Api\V1\HealthController::class, 'ready'])->middleware('throttle:public');

    // Payment provider callbacks: no session, authenticated by the provider signature inside the handler.
    Route::post('webhooks/payments/{gateway}', PaymentWebhookController::class)->middleware('throttle:120,1')->where('gateway', '[a-z0-9_-]{2,30}');

    // ---- Phase 8: PUBLIC marketplace (no auth, no tenant). Reads only marketplace_* tables. ----
    // These routes exist only in a deployment with the central role (documentation/DEPLOYMENT_ARCHITECTURE.md section 3).
    // What a front end needs to dress a page for the domain it was reached on. Presentation only; grants nothing.
    Route::get('host/config', [\App\Http\Controllers\Api\V1\HostConfigController::class, 'show'])->middleware('throttle:public');

    if (Roles::central()) Route::prefix('public')->middleware('throttle:public')->group(function () {
        Route::get('meta', [PublicMarketplaceController::class, 'meta']);
        Route::get('facilities', [PublicMarketplaceController::class, 'index']);
        Route::get('medicines', [PublicMarketplaceController::class, 'medicines']);
        Route::get('services', [PublicMarketplaceController::class, 'services']);
        Route::get('doctors', [\App\Http\Controllers\Api\V1\PublicDiscoveryController::class, 'doctors']);
        Route::get('insurers', [\App\Http\Controllers\Api\V1\PublicDiscoveryController::class, 'insurers']);
        Route::get('suggest', [\App\Http\Controllers\Api\V1\PublicDiscoveryController::class, 'suggest'])->withoutMiddleware('throttle:public')->middleware('throttle:public-suggest');
        Route::get('facilities/{slug}', [PublicMarketplaceController::class, 'show'])->where('slug', '[a-z0-9-]{1,80}');
        Route::post('facilities/{slug}/booking-requests', [PublicMarketplaceController::class, 'requestBooking'])->where('slug', '[a-z0-9-]{1,80}')->middleware('throttle:public-booking');
        Route::post('booking-requests/lookup', [PublicMarketplaceController::class, 'lookup'])->middleware('throttle:public-lookup');
        Route::post('booking-requests/cancel', [PublicMarketplaceController::class, 'cancel'])->middleware('throttle:public-lookup');
        Route::post('booking-requests/reschedule', [PublicMarketplaceController::class, 'reschedule'])->middleware('throttle:public-lookup');
    });

    // ---- Patient accounts (the website after signing in, and the patient app). Their own guard: a staff token is refused here and a patient token is refused everywhere else. ----
    if (Roles::central()) Route::prefix('patient')->group(function () {
        Route::post('register', [PatientAuthController::class, 'register'])->middleware('throttle:patient-register');
        Route::post('login', [PatientAuthController::class, 'login'])->middleware('throttle:auth');
        Route::middleware(['auth:patient', 'patient', 'throttle:patient-api'])->group(function () {
            Route::post('logout', [PatientAuthController::class, 'logout']);
            Route::get('me', [PatientAuthController::class, 'me']);
            Route::patch('me', [PatientAuthController::class, 'update']);
            Route::post('password', [PatientAuthController::class, 'password'])->middleware('throttle:auth');
            Route::post('close-account', [PatientAuthController::class, 'close'])->middleware('throttle:auth');
            Route::post('connect-code', [PatientPortalController::class, 'connectCode'])->middleware('throttle:10,1');
            Route::get('facilities/{slug}/slots', [PatientPortalController::class, 'slots'])->where('slug', '[a-z0-9-]{1,80}');
            Route::post('facilities/{slug}/bookings', [PatientPortalController::class, 'book'])->where('slug', '[a-z0-9-]{1,80}')->middleware('throttle:10,1');
            Route::get('bookings/{reference}', [PatientPortalController::class, 'booking']);
            Route::post('bookings/{reference}/cancel', [PatientPortalController::class, 'cancel']);
            Route::post('bookings/{reference}/pay', [PatientPortalController::class, 'pay'])->middleware('throttle:20,1');
            Route::post('bookings/{reference}/check-payment', [PatientPortalController::class, 'checkPayment'])->middleware('throttle:20,1');
            Route::get('appointments', [PatientPortalController::class, 'appointments']);
            Route::get('prescriptions', [PatientPortalController::class, 'prescriptions']);
            Route::get('bills', [PatientPortalController::class, 'bills']);
            Route::get('lab-results', [PatientPortalController::class, 'labResults']);
        });
    });

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');
    // Forgotten and first-time passwords (a one-time code sent by email). No login needed; tightly rate limited.
    Route::post('auth/password/forgot', [\App\Http\Controllers\Api\V1\PasswordController::class, 'forgot'])->middleware('throttle:password-forgot');
    Route::post('auth/password/reset', [\App\Http\Controllers\Api\V1\PasswordController::class, 'reset'])->middleware('throttle:auth');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        // A token issued before MFA is completed may do exactly one thing: verify MFA.
        Route::post('auth/mfa/verify', [MfaController::class, 'verify'])->middleware(['throttle:auth', 'abilities:mfa-pending']);

        // ---- Phase 10: device-side offline sync. Tokens with ONLY the "sync" ability; they cannot call anything else. ----
        Route::middleware(['abilities:sync', 'tenant', 'module:sync', 'sync.device'])->prefix('sync')->group(function () {
            Route::get('changes', [SyncController::class, 'changes']);
            Route::get('snapshot', [SyncController::class, 'snapshot']);
            Route::post('mutations', [SyncController::class, 'push']);
            Route::get('my-conflicts', [SyncController::class, 'myConflicts']);
        });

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
                Route::post('organizations/{id}/demo/extend', [PlatformOrganizationController::class, 'extendDemo'])->middleware('platform:platform.organizations.manage');
                Route::post('demo/load', [PlatformOrganizationController::class, 'loadDemo'])->middleware('platform:platform.organizations.manage');
                Route::post('organizations/{id}/subscription', [PlatformOrganizationController::class, 'subscribe'])->middleware('platform:platform.subscriptions.manage');
                Route::put('organizations/{id}/modules/{code}', [PlatformOrganizationController::class, 'toggleModule'])->middleware('platform:platform.modules.manage');
                Route::post('organizations/{id}/access-requests', [PlatformOrganizationController::class, 'requestAccess'])->middleware('platform:platform.access_grants.request');
                Route::put('organizations/{id}/entitlements', [PlatformOrganizationController::class, 'overrideEntitlements'])->middleware('platform:platform.subscriptions.manage');
                Route::get('plans', [PlatformOrganizationController::class, 'plans'])->middleware('platform:platform.organizations.view');
                Route::patch('plans/{code}', [PlatformOrganizationController::class, 'updatePlan'])->middleware('platform:platform.plans.manage');
                Route::get('subscription-invoices', [PlatformOrganizationController::class, 'invoices'])->middleware('platform:platform.subscriptions.manage');
                Route::post('subscription-invoices/{id}/paid', [PlatformOrganizationController::class, 'invoicePaid'])->middleware('platform:platform.subscriptions.manage');
                Route::post('subscription-invoices/{id}/void', [PlatformOrganizationController::class, 'invoiceVoid'])->middleware('platform:platform.subscriptions.manage');
                Route::get('marketplace/profiles', [PlatformMarketplaceController::class, 'index'])->middleware('platform:platform.marketplace.manage');
                Route::post('marketplace/profiles/{id}/review', [PlatformMarketplaceController::class, 'review'])->middleware('platform:platform.marketplace.manage');
                Route::put('marketplace/profiles/{id}/settlement-account', [PlatformMarketplaceController::class, 'settlement'])->middleware('platform:platform.marketplace.manage');
                Route::get('domains', [PlatformDomainController::class, 'index'])->middleware('platform:platform.domains.view');
                Route::post('domains/{id}/suspend', [PlatformDomainController::class, 'suspend'])->middleware('platform:platform.domains.manage');
                Route::post('domains/{id}/reinstate', [PlatformDomainController::class, 'reinstate'])->middleware('platform:platform.domains.manage');
                Route::get('deployments', [PlatformDeploymentController::class, 'index'])->middleware('platform:platform.deployments.manage');
                Route::post('deployments', [PlatformDeploymentController::class, 'store'])->middleware('platform:platform.deployments.manage');
                Route::put('organizations/{id}/deployment', [PlatformDeploymentController::class, 'assign'])->middleware('platform:platform.deployments.manage');
                Route::get('integrations/connections', [PlatformIntegrationController::class, 'index'])->middleware('platform:platform.integrations.manage');
                Route::post('integrations/connections', [PlatformIntegrationController::class, 'store'])->middleware('platform:platform.integrations.manage');
                Route::put('integrations/connections/{id}/scopes', [PlatformIntegrationController::class, 'scopes'])->middleware('platform:platform.integrations.manage');
                Route::post('integrations/connections/{id}/suspend', [PlatformIntegrationController::class, 'suspend'])->middleware('platform:platform.integrations.manage');
                Route::post('integrations/connections/{id}/reinstate', [PlatformIntegrationController::class, 'reinstate'])->middleware('platform:platform.integrations.manage');
                Route::post('integrations/connections/{id}/revoke', [PlatformIntegrationController::class, 'revoke'])->middleware('platform:platform.integrations.manage');
                Route::post('integrations/connections/{id}/public-key', [PlatformIntegrationController::class, 'publicKey'])->middleware('platform:platform.integrations.manage');
                Route::get('provider-profiles', [PlatformIntegrationController::class, 'providerProfiles'])->middleware('platform:platform.marketplace.manage');
                Route::post('provider-profiles/{id}/review', [PlatformIntegrationController::class, 'reviewProfile'])->middleware('platform:platform.marketplace.manage');
            });

            // ---- Tenant-scoped API: tenant comes from the authenticated membership ----
            Route::middleware('tenant')->group(function () {
                Route::get('organization', [OrganizationController::class, 'show']);
                Route::patch('organization', [OrganizationController::class, 'update']);
                Route::get('organization/subscription', [OrganizationController::class, 'subscription']);
                Route::get('organization/entitlements', [OrganizationController::class, 'entitlements']);
                Route::get('organization/invoices', [OrganizationController::class, 'invoices']);

                Route::get('reports/operations', [ReportController::class, 'operations']);
                Route::get('reports/clinical', [ReportController::class, 'clinical']);
                Route::get('reports/finance', [ReportController::class, 'finance']);

                Route::get('notifications', [CommunicationController::class, 'notifications']);
                Route::get('notifications/unread-count', [CommunicationController::class, 'unreadCount']);
                Route::post('notifications/read-all', [CommunicationController::class, 'markAllRead']);
                Route::post('notifications/{id}/read', [CommunicationController::class, 'markRead']);
                Route::get('messages/outbox', [CommunicationController::class, 'outbox']);
                Route::post('messages/outbox/{id}/retry', [CommunicationController::class, 'retry']);
                Route::post('messages/outbox/{id}/cancel', [CommunicationController::class, 'cancel']);
                Route::get('staff-messages', [CommunicationController::class, 'inbox']);
                Route::get('staff-messages/sent', [CommunicationController::class, 'sent']);
                Route::post('staff-messages', [CommunicationController::class, 'send']);
                Route::get('staff-messages/{id}', [CommunicationController::class, 'show']);
                Route::get('organization/branding', [BrandingController::class, 'show']);
                Route::put('organization/branding', [BrandingController::class, 'update']);

                // ---- Deployment and domains (delivery phase 1) ----
                Route::get('deployment', [DomainController::class, 'deployment']);
                Route::get('domains', [DomainController::class, 'index']);
                Route::post('domains', [DomainController::class, 'store']);
                Route::get('domains/{id}', [DomainController::class, 'show']);
                Route::post('domains/{id}/verify', [DomainController::class, 'verify']);
                Route::post('domains/{id}/primary', [DomainController::class, 'primary']);
                Route::post('domains/{id}/suspend', [DomainController::class, 'suspend']);
                Route::post('domains/{id}/reinstate', [DomainController::class, 'reinstate']);
                Route::post('domains/{id}/retry', [DomainController::class, 'retry']);
                Route::delete('domains/{id}', [DomainController::class, 'destroy']);

                // ---- Connection to the central platform (delivery phase 2) ----
                Route::get('integrations/connections', [IntegrationAdminController::class, 'index']);
                Route::get('integrations/connections/{id}/events', [IntegrationAdminController::class, 'events']);
                Route::put('integrations/connections/{id}/webhook', [IntegrationAdminController::class, 'registerWebhook']);
                Route::post('integrations/connections/{id}/webhook/secret', [IntegrationAdminController::class, 'rotateWebhookSecret']);
                Route::post('integrations/connections/{id}/credentials/rotate', [IntegrationAdminController::class, 'rotate']);
                Route::post('integrations/connections/{id}/credentials/{keyId}/retire', [IntegrationAdminController::class, 'retire']);
                Route::get('integrations/conflicts', [IntegrationAdminController::class, 'conflicts']);
                Route::post('integrations/conflicts/{id}/resolve', [IntegrationAdminController::class, 'resolveConflict']);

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
                Route::post('users/{membershipId}/invite', [UserController::class, 'invite']);


                // ---- Phase 2: patients (module: patients) ----
                Route::middleware('module:patients')->group(function () {
                    Route::get('patients', [PatientController::class, 'index']);
                    Route::post('patients', [PatientController::class, 'store']);
                    Route::get('patients/{id}', [PatientController::class, 'show']);
                    Route::patch('patients/{id}', [PatientController::class, 'update']);
                    Route::post('patients/{id}/merge', [PatientController::class, 'merge']);
                    Route::post('patients/{id}/death', [DeathController::class, 'store']);
                    Route::get('patients/{id}/death', [DeathController::class, 'show']);
                    Route::post('patients/{id}/death/reverse', [DeathController::class, 'reverse']);
                    Route::post('death-records/{id}/certificate', [DeathAftercareController::class, 'issueCertificate']);
                    Route::get('death-records/{id}/certificates', [DeathAftercareController::class, 'certificatesForDeath']);
                    Route::post('death-certificates/{id}/void', [DeathAftercareController::class, 'voidCertificate']);
                    Route::get('death-certificates/{id}/document', [DeathAftercareController::class, 'certificateDocument']);
                    Route::post('death-records/{id}/notify-next-of-kin', [DeathAftercareController::class, 'notifyNextOfKin']);
                    Route::post('death-records/{id}/mortuary', [DeathAftercareController::class, 'receive']);
                    Route::get('mortuary-cases', [DeathAftercareController::class, 'cases']);
                    Route::get('mortuary-cases/{id}', [DeathAftercareController::class, 'showCase']);
                    Route::post('mortuary-cases/{id}/move', [DeathAftercareController::class, 'move']);
                    Route::post('mortuary-cases/{id}/hold', [DeathAftercareController::class, 'hold']);
                    Route::post('mortuary-cases/{id}/hold/lift', [DeathAftercareController::class, 'liftHold']);
                    Route::post('mortuary-cases/{id}/release', [DeathAftercareController::class, 'release']);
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
                    Route::get('appointments/online', [AppointmentController::class, 'online']);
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


                // ---- Phase 3: clinical records (modules: patients + clinical) ----
                Route::middleware(['module:patients', 'module:clinical'])->group(function () {
                    Route::get('encounters', [EncounterController::class, 'index']);
                    Route::post('encounters', [EncounterController::class, 'store']);
                    Route::get('encounters/{id}', [EncounterController::class, 'show']);
                    Route::post('encounters/{id}/complete', [EncounterController::class, 'complete']);
                    Route::post('encounters/{id}/cancel', [EncounterController::class, 'cancel']);

                    Route::post('encounters/{id}/notes', [ClinicalNoteController::class, 'store']);
                    Route::get('clinical-notes/{id}', [ClinicalNoteController::class, 'show']);
                    Route::post('clinical-notes/{id}/versions', [ClinicalNoteController::class, 'addVersion']);
                    Route::post('clinical-notes/{id}/sign', [ClinicalNoteController::class, 'sign']);
                    Route::post('clinical-notes/{id}/amend', [ClinicalNoteController::class, 'amend']);

                    Route::post('encounters/{id}/vital-signs', [VitalSignController::class, 'store']);
                    Route::get('patients/{id}/vital-signs', [VitalSignController::class, 'forPatient']);
                    Route::post('vital-signs/{id}/entered-in-error', [VitalSignController::class, 'markError']);

                    Route::get('diagnoses', [DiagnosisController::class, 'catalogue']);
                    Route::post('encounters/{id}/diagnoses', [DiagnosisController::class, 'store']);
                    Route::patch('encounter-diagnoses/{id}', [DiagnosisController::class, 'update']);

                    Route::post('encounters/{id}/prescriptions', [PrescriptionController::class, 'store']);
                    Route::get('prescriptions/{id}', [PrescriptionController::class, 'show']);
                    Route::post('prescriptions/{id}/cancel', [PrescriptionController::class, 'cancel']);
                    Route::get('patients/{id}/prescriptions', [PrescriptionController::class, 'forPatient']);
                    Route::post('prescription-items/{id}/stop', [PrescriptionController::class, 'stop']);

                    Route::get('prescriptions/{id}/document', [PrescriptionController::class, 'document'])->middleware('printable:prescription');
                    Route::post('prescriptions/{id}/revise', [PrescriptionController::class, 'revise']);
                    Route::post('prescriptions/{id}/repeat', [PrescriptionController::class, 'repeat']);

                    Route::get('encounters/{id}/diagnoses', [DiagnosisController::class, 'forEncounter']);
                    Route::get('patients/{id}/diagnoses', [DiagnosisController::class, 'forPatient']);

                    Route::post('encounters/{id}/referrals', [ReferralController::class, 'store']);
                    Route::get('referrals', [ReferralController::class, 'index']);
                    Route::get('referrals/{id}', [ReferralController::class, 'show']);
                    Route::get('referrals/{id}/letter', [ReferralController::class, 'letter'])->middleware('printable:referral_letter');
                    Route::post('referrals/{id}/attachments', [ReferralController::class, 'attach']);
                    Route::get('referrals/{id}/attachments', [ReferralController::class, 'attachments']);
                    Route::get('referrals/{id}/attachments/{attachmentId}', [ReferralController::class, 'downloadAttachment']);
                    Route::patch('referrals/{id}', [ReferralController::class, 'update']);
                    Route::get('patients/{id}/referrals', [ReferralController::class, 'forPatient']);

                    Route::middleware('module:nursing')->group(function () {
                        Route::post('encounters/{id}/fluid-entries', [FluidAssessmentController::class, 'addFluid']);
                        Route::get('encounters/{id}/fluid-balance', [FluidAssessmentController::class, 'encounterBalance']);
                        Route::get('patients/{id}/fluid-balance', [FluidAssessmentController::class, 'patientBalance']);
                        Route::post('fluid-entries/{id}/entered-in-error', [FluidAssessmentController::class, 'fluidInError']);
                        Route::post('encounters/{id}/nursing-assessments', [FluidAssessmentController::class, 'addAssessment']);
                        Route::get('patients/{id}/nursing-assessments', [FluidAssessmentController::class, 'patientAssessments']);
                        Route::post('nursing-assessments/{id}/entered-in-error', [FluidAssessmentController::class, 'assessmentInError']);
                        Route::get('patients/{id}/care-plans', [NursingController::class, 'carePlans']);
                        Route::post('encounters/{id}/care-plans', [NursingController::class, 'createCarePlan']);
                        Route::post('care-plans/{id}/tasks', [NursingController::class, 'addTask']);
                        Route::post('care-plan-tasks/{id}/finish', [NursingController::class, 'finishTask']);
                        Route::post('encounters/{id}/handovers', [NursingController::class, 'handover']);
                        Route::post('prescription-items/{id}/administrations', [NursingController::class, 'administer']);
                        Route::post('medication-administrations/{id}/correct', [NursingController::class, 'correct']);
                        Route::get('patients/{id}/mar', [NursingController::class, 'mar']);
                    });
                });


                // ---- Phase 4a: laboratory (modules: patients + laboratory) ----
                Route::middleware(['module:patients', 'module:laboratory'])->group(function () {
                    Route::get('lab-tests', [LabCatalogueController::class, 'tests']);
                    Route::get('lab-panels', [LabCatalogueController::class, 'panels']);
                    Route::post('lab-panels', [LabCatalogueController::class, 'createPanel']);
                    Route::patch('lab-panels/{id}', [LabCatalogueController::class, 'updatePanel']);
                    Route::post('lab-test-categories', [LabCatalogueController::class, 'createCategory']);
                    Route::post('lab-tests', [LabCatalogueController::class, 'createTest']);
                    Route::patch('lab-tests/{id}', [LabCatalogueController::class, 'updateTest']);
                    Route::post('lab-tests/{id}/parameters', [LabCatalogueController::class, 'addParameter']);
                    Route::post('lab-parameters/{id}/ranges', [LabCatalogueController::class, 'addRange']);
                    Route::patch('lab-parameters/{id}', [LabCatalogueController::class, 'updateParameter']);
                    Route::post('lab-request-items/{id}/microbiology', [LabExtrasController::class, 'enterMicrobiology']);
                    Route::get('lab-request-items/{id}/microbiology', [LabExtrasController::class, 'showMicrobiology']);
                    Route::post('lab-request-items/{id}/outsource', [LabExtrasController::class, 'outsource']);
                    Route::get('lab-outsourced', [LabExtrasController::class, 'outsourcedList']);
                    Route::post('lab-outsourced/{id}/received', [LabExtrasController::class, 'outsourcedReceived']);
                    Route::post('lab-outsourced/{id}/cancel', [LabExtrasController::class, 'outsourcedCancel']);
                    Route::get('lab-instruments', [LabExtrasController::class, 'instruments']);
                    Route::post('lab-instruments', [LabExtrasController::class, 'createInstrument']);
                    Route::patch('lab-instruments/{id}', [LabExtrasController::class, 'updateInstrument']);
                    Route::post('lab-instruments/{id}/results', [LabExtrasController::class, 'receiveInstrumentResults']);
                    Route::get('lab-instrument-results', [LabExtrasController::class, 'instrumentResults']);
                    Route::post('lab-instrument-results/accept', [LabExtrasController::class, 'acceptInstrumentResults']);
                    Route::post('lab-instrument-results/{id}/reject', [LabExtrasController::class, 'rejectInstrumentResult']);

                    Route::get('lab-requests', [LabRequestController::class, 'index']);
                    Route::post('lab-requests', [LabRequestController::class, 'store']);
                    Route::get('lab-requests/{id}', [LabRequestController::class, 'show']);
                    Route::post('lab-requests/{id}/cancel', [LabRequestController::class, 'cancel']);
                    Route::post('lab-requests/{id}/tests', [LabRequestController::class, 'addTests']);
                    Route::post('lab-request-items/{id}/cancel', [LabRequestController::class, 'cancelItem']);
                    Route::get('patients/{id}/lab-results', [LabRequestController::class, 'patientResults']);
                    Route::get('lab-requests/{id}/report', [LabRequestController::class, 'report'])->middleware('printable:lab_report');
                    Route::post('lab-requests/{id}/samples', [LabRequestController::class, 'collect']);
                    Route::post('lab-samples/{id}/receive', [LabRequestController::class, 'receive']);
                    Route::post('lab-samples/{id}/reject', [LabRequestController::class, 'rejectSample']);
                    Route::get('lab-samples/{id}/events', [LabRequestController::class, 'sampleEvents']);
                    Route::post('lab-request-items/{id}/results', [LabRequestController::class, 'enterResults']);
                    Route::post('lab-request-items/{id}/verify', [LabRequestController::class, 'verify']);
                    Route::post('lab-request-items/{id}/release', [LabRequestController::class, 'release']);
                    Route::delete('lab-request-items/{id}/release', [LabRequestController::class, 'withdrawRelease']);
                    Route::post('lab-results/{id}/correct', [LabRequestController::class, 'correct']);
                    Route::get('critical-results', [LabRequestController::class, 'criticalResults']);
                    Route::post('critical-results/{id}/acknowledge', [LabRequestController::class, 'acknowledge']);
                    Route::get('lab-quality-controls', [LabRequestController::class, 'qcRuns']);
                    Route::post('lab-quality-controls', [LabRequestController::class, 'recordQc']);
                });

                // ---- Phase 4b: radiology (modules: patients + radiology) ----
                Route::middleware(['module:patients', 'module:radiology'])->group(function () {
                    Route::get('imaging-services', [ImagingController::class, 'services']);
                    Route::post('imaging-services', [ImagingController::class, 'createService']);
                    Route::patch('imaging-services/{id}', [ImagingController::class, 'updateService']);

                    Route::get('imaging-requests', [ImagingController::class, 'index']);
                    Route::post('imaging-requests', [ImagingController::class, 'store']);
                    Route::get('imaging-requests/{id}', [ImagingController::class, 'show']);
                    Route::post('imaging-requests/{id}/schedule', [ImagingController::class, 'schedule']);
                    Route::post('imaging-requests/{id}/cancel', [ImagingController::class, 'cancel']);
                    Route::post('imaging-requests/{id}/start-study', [ImagingController::class, 'startStudy']);
                    Route::post('imaging-studies/{id}/complete', [ImagingController::class, 'completeStudy']);
                    Route::post('imaging-studies/{id}/files', [ImagingController::class, 'uploadFile']);
                    Route::get('imaging-files/{id}', [ImagingController::class, 'downloadFile']);
                    Route::delete('imaging-files/{id}', [ImagingController::class, 'removeFile']);
                    Route::post('imaging-studies/{id}/report', [ImagingController::class, 'startReport']);
                    Route::post('imaging-reports/{id}/versions', [ImagingController::class, 'reviseReport']);
                    Route::post('imaging-reports/{id}/finalise', [ImagingController::class, 'finaliseReport']);
                    Route::post('imaging-reports/{id}/amend', [ImagingController::class, 'amendReport']);
                });


                // ---- Phase 5a: inventory and procurement (module: inventory) ----
                Route::middleware('module:inventory')->group(function () {
                    Route::get('inventory-categories', [InventoryController::class, 'categories']);
                    Route::post('inventory-categories', [InventoryController::class, 'createCategory']);
                    Route::get('inventory-items', [InventoryController::class, 'items']);
                    Route::post('inventory-items', [InventoryController::class, 'createItem']);
                    Route::get('inventory-items/{id}', [InventoryController::class, 'item']);
                    Route::patch('inventory-items/{id}', [InventoryController::class, 'updateItem']);
                    Route::get('stock-locations', [InventoryController::class, 'locations']);
                    Route::post('stock-locations', [InventoryController::class, 'createLocation']);
                    Route::get('suppliers', [InventoryController::class, 'suppliers']);
                    Route::post('suppliers', [InventoryController::class, 'createSupplier']);
                    Route::patch('suppliers/{id}', [InventoryController::class, 'updateSupplier']);

                    Route::get('stock', [InventoryController::class, 'stock']);
                    Route::get('stock-movements', [InventoryController::class, 'movements']);
                    Route::get('inventory/overview', [InventoryController::class, 'overview']);
                    Route::get('inventory/expiring', [InventoryController::class, 'expiring']);
                    Route::get('inventory/reorder-alerts', [InventoryController::class, 'reorderAlerts']);
                    Route::get('inventory/reconcile', [InventoryController::class, 'reconcile']);
                    Route::post('stock-adjustments', [InventoryController::class, 'adjust']);
                    Route::post('stock-transfers', [InventoryController::class, 'transfer']);
                    Route::post('stock/write-off-expired', [InventoryController::class, 'writeOffExpired']);

                    Route::get('purchase-requests', [ProcurementController::class, 'requests']);
                    Route::post('purchase-requests', [ProcurementController::class, 'createRequest']);
                    Route::get('purchase-requests/{id}', [ProcurementController::class, 'showRequest']);
                    Route::post('purchase-requests/{id}/decision', [ProcurementController::class, 'decideRequest']);
                    Route::get('purchase-orders', [ProcurementController::class, 'orders']);
                    Route::post('purchase-orders', [ProcurementController::class, 'createOrder']);
                    Route::get('purchase-orders/{id}', [ProcurementController::class, 'showOrder']);
                    Route::post('purchase-orders/{id}/approve', [ProcurementController::class, 'approveOrder']);
                    Route::post('purchase-orders/{id}/cancel', [ProcurementController::class, 'cancelOrder']);
                    Route::post('purchase-orders/{id}/receipts', [ProcurementController::class, 'receive']);
                    Route::get('purchase-orders/{id}/receipts', [ProcurementController::class, 'receipts']);
                });

                // ---- Phase 5b: pharmacy (modules: patients + pharmacy + inventory) ----
                Route::middleware(['module:patients', 'module:pharmacy', 'module:inventory'])->group(function () {
                    Route::get('medication-categories', [FormularyController::class, 'categories']);
                    Route::post('medication-categories', [FormularyController::class, 'createCategory']);
                    Route::get('medications', [FormularyController::class, 'medications']);
                    Route::post('medications', [FormularyController::class, 'createMedication']);
                    Route::patch('medications/{id}', [FormularyController::class, 'updateMedication']);
                    Route::get('medication-interactions', [FormularyController::class, 'interactions']);
                    Route::post('medication-interactions', [FormularyController::class, 'createInteraction']);

                    Route::get('pharmacy/prescriptions', [PharmacyController::class, 'queue']);
                    Route::get('pharmacy/prescriptions/{id}', [PharmacyController::class, 'show']);
                    Route::get('pharmacy/witnesses', [PharmacyController::class, 'witnesses']);
                    Route::post('pharmacy/prescriptions/{id}/verify', [PharmacyController::class, 'verify']);
                    Route::post('pharmacy/prescriptions/{id}/dispense', [PharmacyController::class, 'dispense']);
                    Route::post('pharmacy/sales', [PharmacyController::class, 'sell']);
                    Route::get('pharmacy/sales', [PharmacyController::class, 'sales']);
                    Route::get('pharmacy/sales/summary', [PharmacyController::class, 'salesSummary']);
                    Route::get('pharmacy/sales/{id}', [PharmacyController::class, 'sale']);
                    Route::get('pharmacy/sales/{id}/receipt', [PharmacyController::class, 'saleReceipt'])->middleware('printable:sale_receipt');
                    Route::post('pharmacy/sales/{id}/void', [PharmacyController::class, 'voidSale']);
                    Route::post('pharmacy/sales/{id}/return', [PharmacyController::class, 'returnGoods']);
                    Route::post('pharmacy/shifts', [PharmacyController::class, 'openShift']);
                    Route::get('pharmacy/shifts', [PharmacyController::class, 'shiftList']);
                    Route::get('pharmacy/shifts/current', [PharmacyController::class, 'currentShift']);
                    Route::post('pharmacy/shifts/{id}/close', [PharmacyController::class, 'closeShift']);
                    Route::get('pharmacy/dispensations', [PharmacyController::class, 'dispensations']);
                });

                // ---- Phase 6a: billing and payments (modules: finance + patients) ----
                Route::middleware(['module:finance', 'module:patients'])->group(function () {
                    Route::get('billable-services', [FinanceController::class, 'services']);
                    Route::post('billable-services', [FinanceController::class, 'createService']);
                    Route::patch('billable-services/{id}', [FinanceController::class, 'updateService']);

                    Route::get('invoices', [FinanceController::class, 'invoices']);
                    Route::post('invoices', [FinanceController::class, 'createInvoice']);
                    Route::get('invoices/{id}', [FinanceController::class, 'showInvoice']);
                    Route::post('invoices/{id}/items', [FinanceController::class, 'addItem']);
                    Route::delete('invoices/{id}/items/{itemId}', [FinanceController::class, 'removeItem']);
                    Route::put('invoices/{id}/discount', [FinanceController::class, 'discount']);
                    Route::post('invoices/{id}/issue', [FinanceController::class, 'issue']);
                    Route::put('invoices/{id}/price-list', [FinanceExtrasController::class, 'setInvoicePriceList']);
                    Route::post('invoices/{id}/credit-notes', [FinanceExtrasController::class, 'issueCreditNote']);
                    Route::get('invoices/{id}/credit-notes', [FinanceExtrasController::class, 'creditNotes']);
                    Route::get('credit-notes/{id}', [FinanceExtrasController::class, 'showCreditNote']);
                    Route::post('deposits', [FinanceExtrasController::class, 'receiveDeposit']);
                    Route::get('deposits', [FinanceExtrasController::class, 'deposits']);
                    Route::post('deposits/{id}/apply', [FinanceExtrasController::class, 'applyDeposit']);
                    Route::post('deposits/{id}/refund', [FinanceExtrasController::class, 'refundDeposit']);
                    Route::post('invoices/{id}/void', [FinanceController::class, 'void']);
                    Route::post('invoices/{id}/payments', [FinanceController::class, 'pay']);
                    Route::post('invoices/{id}/payment-intents', [FinanceController::class, 'createIntent']);
                    Route::get('invoices/{id}/payment-intents', [FinanceController::class, 'intents']);
                    Route::post('payment-intents/{id}/cancel', [FinanceController::class, 'cancelIntent']);
                    Route::post('payment-intents/{id}/resolve', [FinanceController::class, 'resolveIntent']);
                    Route::get('payments', [FinanceController::class, 'listPayments']);
                    Route::post('payments/{id}/refunds', [FinanceController::class, 'requestRefund']);
                    Route::get('refunds', [FinanceController::class, 'refunds']);
                    Route::post('refunds/{id}/decision', [FinanceController::class, 'decideRefund']);
                    Route::post('refunds/{id}/payout', [FinanceController::class, 'payoutRefund']);
                    Route::get('refunds/{id}/receipt', [FinanceController::class, 'refundReceipt'])->middleware('printable:refund_receipt');
                    Route::get('payments/{id}/receipt', [FinanceController::class, 'paymentReceipt'])->middleware('printable:payment_receipt');

                    Route::get('finance/trial-balance', [FinanceController::class, 'trialBalance']);
                    Route::get('finance/receivables-aging', [FinanceController::class, 'aging']);
                    Route::get('finance/collections', [FinanceController::class, 'collections']);
                    Route::get('finance/reconcile', [FinanceController::class, 'reconcile']);

                    // ---- Phase 6b: insurance and HMO claims (module: insurance) ----
                    Route::middleware('module:insurance')->group(function () {
                        Route::get('insurers', [InsuranceController::class, 'insurers']);
                        Route::post('insurers', [InsuranceController::class, 'createInsurer']);
                        Route::patch('insurers/{id}', [InsuranceController::class, 'updateInsurer']);
                        Route::get('patient-policies', [InsuranceController::class, 'policies']);
                        Route::post('patient-policies', [InsuranceController::class, 'createPolicy']);
                        Route::get('patient-policies/{id}', [InsuranceController::class, 'showPolicy']);
                        Route::patch('patient-policies/{id}', [InsuranceController::class, 'updatePolicy']);
                        Route::get('claims/aging', [InsuranceController::class, 'aging']);
                        Route::get('claims/export', [FinanceExtrasController::class, 'submissionExport']);
                        Route::post('claims/remittance/preview', [FinanceExtrasController::class, 'remittancePreview']);
                        Route::post('claims/remittance/apply', [FinanceExtrasController::class, 'remittanceApply']);
                        Route::get('insurers/{id}/prices', [FinanceExtrasController::class, 'insurerPrices']);
                        Route::put('insurers/{id}/prices', [FinanceExtrasController::class, 'setInsurerPrices']);
                        Route::get('claims', [InsuranceController::class, 'claims']);
                        Route::post('claims', [InsuranceController::class, 'createClaim']);
                        Route::get('claims/{id}', [InsuranceController::class, 'showClaim']);
                        Route::post('claims/{id}/submit', [InsuranceController::class, 'submitClaim']);
                        Route::post('claims/{id}/adjudicate', [InsuranceController::class, 'adjudicateClaim']);
                        Route::post('claims/{id}/settlements', [InsuranceController::class, 'settleClaim']);
                        Route::post('claims/{id}/close', [InsuranceController::class, 'closeClaim']);
                        Route::post('claims/{id}/cancel', [InsuranceController::class, 'cancelClaim']);
                        Route::post('claims/{id}/resubmit', [InsuranceController::class, 'resubmitClaim']);
                        Route::get('claims/{id}/form', [InsuranceController::class, 'claimForm'])->middleware('printable:claim_form');

                        Route::get('pre-authorizations', [PreAuthorizationController::class, 'index']);
                        Route::post('pre-authorizations', [PreAuthorizationController::class, 'store']);
                        Route::get('pre-authorizations/{id}', [PreAuthorizationController::class, 'show']);
                        Route::post('pre-authorizations/{id}/decision', [PreAuthorizationController::class, 'decide']);
                        Route::post('pre-authorizations/{id}/cancel', [PreAuthorizationController::class, 'cancel']);
                    });
                });
                // ---- Phase 7a: wards, beds, admissions (module: admissions) ----
                Route::middleware(['module:admissions', 'module:patients'])->group(function () {
                    Route::get('wards', [AdmissionController::class, 'wards']);
                    Route::post('wards', [AdmissionController::class, 'createWard']);
                    Route::get('wards/{id}', [AdmissionController::class, 'ward']);
                    Route::patch('wards/{id}', [AdmissionController::class, 'updateWard']);
                    Route::post('wards/{id}/beds', [AdmissionController::class, 'createBeds']);
                    Route::get('beds', [AdmissionController::class, 'beds']);
                    Route::post('beds/{id}/status', [AdmissionController::class, 'setBedStatus']);
                    Route::get('admissions/occupancy', [AdmissionController::class, 'occupancy']);
                    Route::get('admissions/attending', [AdmissionController::class, 'attending']);
                    Route::get('admissions', [AdmissionController::class, 'index']);
                    Route::post('admissions', [AdmissionController::class, 'admit']);
                    Route::get('admissions/{id}', [AdmissionController::class, 'show']);
                    Route::post('admissions/{id}/transfer', [AdmissionController::class, 'transfer']);
                    Route::post('admissions/{id}/discharge', [AdmissionController::class, 'discharge']);
                    Route::post('admissions/{id}/prescriptions', [PrescriptionController::class, 'storeForStay'])->middleware('module:clinical');
                    Route::post('admissions/{id}/imaging-requests', [ImagingController::class, 'storeForStay'])->middleware(['module:clinical', 'module:radiology']);
                    Route::get('admissions/{id}/bed-days', [AdmissionController::class, 'bedDays']);
                    Route::post('admissions/{id}/bed-days/accrue', [AdmissionController::class, 'accrueBedDays']);
                    Route::post('admissions/{id}/bed-days/bill', [AdmissionController::class, 'billBedDays']);

                    Route::post('wards/{id}/rounds', [WardRoundController::class, 'start']);
                    Route::get('wards/{id}/rounds', [WardRoundController::class, 'index']);
                    Route::get('admissions/{id}/round-entries', [WardRoundController::class, 'forStay']);
                    Route::get('ward-rounds/{id}', [WardRoundController::class, 'show']);
                    Route::post('ward-rounds/{id}/entries', [WardRoundController::class, 'addEntry']);
                    Route::post('ward-rounds/{id}/end', [WardRoundController::class, 'end']);

                    Route::middleware('module:nursing')->group(function () {
                        Route::get('wards/{id}/medicines', [MedicineChartController::class, 'ward']);
                        Route::get('admissions/{id}/medicines', [MedicineChartController::class, 'stay']);
                        Route::get('medication-administrations/witnesses', [MedicineChartController::class, 'witnesses']);
                        Route::get('wards/{id}/handover-draft', [WardHandoverController::class, 'draft']);
                        Route::get('wards/{id}/handovers', [WardHandoverController::class, 'index']);
                        Route::post('wards/{id}/handovers', [WardHandoverController::class, 'store']);
                        Route::get('ward-handovers/{id}', [WardHandoverController::class, 'show']);
                        Route::post('ward-handovers/{id}/acknowledge', [WardHandoverController::class, 'acknowledge']);
                    });
                });

                // ---- Phase 7b: emergency department (modules: emergency + patients; admitting also needs admissions) ----
                Route::middleware(['module:emergency', 'module:patients'])->group(function () {
                    Route::get('emergency/board', [EmergencyController::class, 'board']);
                    Route::get('emergency/clinicians', [EmergencyController::class, 'clinicians']);
                    Route::post('emergency/visits', [EmergencyController::class, 'register']);
                    Route::get('emergency/visits/{id}', [EmergencyController::class, 'show']);
                    Route::post('emergency/visits/{id}/triage', [EmergencyController::class, 'triage']);
                    Route::post('emergency/visits/{id}/start-treatment', [EmergencyController::class, 'startTreatment']);
                    Route::post('emergency/visits/{id}/identify', [EmergencyController::class, 'identify']);
                    Route::post('emergency/visits/{id}/record', [EmergencyController::class, 'record']);
                    Route::post('emergency/visits/{id}/close', [EmergencyController::class, 'close']);
                    Route::post('emergency/visits/{id}/resuscitation', [ResuscitationController::class, 'start']);
                    Route::get('emergency/visits/{id}/resuscitations', [ResuscitationController::class, 'forVisit']);
                    Route::post('emergency/resuscitations/{id}/events', [ResuscitationController::class, 'addEvent']);
                    Route::post('emergency/resuscitations/{id}/end', [ResuscitationController::class, 'end']);
                });

                // ---- Phase 7c: operating theatre (modules: theatre + patients) ----
                Route::middleware(['module:theatre', 'module:patients'])->group(function () {
                    Route::get('theatres', [TheatreController::class, 'theatres']);
                    Route::post('theatres', [TheatreController::class, 'createTheatre']);
                    Route::patch('theatres/{id}', [TheatreController::class, 'updateTheatre']);
                    Route::get('theatre/board', [TheatreController::class, 'board']);
                    Route::get('theatre/staff', [TheatreController::class, 'staff']);
                    Route::get('surgical-cases', [TheatreController::class, 'cases']);
                    Route::post('surgical-cases', [TheatreController::class, 'schedule']);
                    Route::get('surgical-cases/{id}', [TheatreController::class, 'show']);
                    Route::patch('surgical-cases/{id}', [TheatreController::class, 'move']);
                    Route::post('surgical-cases/{id}/consent', [TheatreController::class, 'consent']);
                    Route::post('surgical-cases/{id}/checklist/{phase}', [TheatreController::class, 'checklist']);
                    Route::post('surgical-cases/{id}/start', [TheatreController::class, 'start']);
                    Route::post('surgical-cases/{id}/complete', [TheatreController::class, 'complete']);
                    Route::post('surgical-cases/{id}/cancel', [TheatreController::class, 'cancel']);

                    Route::post('surgical-cases/{id}/anaesthesia', [TheatreRecordsController::class, 'startAnaesthesia']);
                    Route::get('surgical-cases/{id}/anaesthesia', [TheatreRecordsController::class, 'showAnaesthesia']);
                    Route::post('anaesthesia-records/{id}/events', [TheatreRecordsController::class, 'addAnaesthesiaEvent']);
                    Route::post('anaesthesia-records/{id}/finalize', [TheatreRecordsController::class, 'finalizeAnaesthesia']);
                    Route::post('surgical-cases/{id}/recovery', [TheatreRecordsController::class, 'startRecovery']);
                    Route::get('surgical-cases/{id}/recovery', [TheatreRecordsController::class, 'showRecovery']);
                    Route::post('recovery-records/{id}/observations', [TheatreRecordsController::class, 'addRecoveryObservation']);
                    Route::post('recovery-records/{id}/discharge', [TheatreRecordsController::class, 'dischargeRecovery']);
                    Route::post('surgical-cases/{id}/implants', [TheatreRecordsController::class, 'addImplant']);
                    Route::get('surgical-cases/{id}/implants', [TheatreRecordsController::class, 'caseImplants']);
                    Route::get('implants', [TheatreRecordsController::class, 'searchImplants']);
                    Route::post('implants/{id}/removal', [TheatreRecordsController::class, 'removeImplant']);
                    Route::middleware('module:inventory')->group(function () {
                        Route::get('theatre/stock', [TheatreController::class, 'stock']);
                        Route::post('surgical-cases/{id}/supplies', [TheatreRecordsController::class, 'addSupply']);
                        Route::get('surgical-cases/{id}/supplies', [TheatreRecordsController::class, 'caseSupplies']);
                    });
                });

                // ---- Phase 7d: human resources (module: hr). The "my/..." routes are self-service for any staff member. ----
                Route::middleware('module:hr')->group(function () {
                    Route::get('hr/public-holidays', [HrExtrasController::class, 'holidays']);
                    Route::post('hr/public-holidays', [HrExtrasController::class, 'addHoliday']);
                    Route::delete('hr/public-holidays/{id}', [HrExtrasController::class, 'removeHoliday']);
                    Route::put('hr/staff/{membershipId}/leave-entitlements', [HrExtrasController::class, 'setEntitlements']);
                    Route::get('hr/staff/{membershipId}/leave-balance', [HrExtrasController::class, 'staffBalance']);
                    Route::get('hr/training-courses', [HrExtrasController::class, 'courses']);
                    Route::post('hr/training-courses', [HrExtrasController::class, 'createCourse']);
                    Route::patch('hr/training-courses/{id}', [HrExtrasController::class, 'updateCourse']);
                    Route::post('hr/staff/{membershipId}/training', [HrExtrasController::class, 'recordTraining']);
                    Route::get('hr/staff/{membershipId}/training', [HrExtrasController::class, 'staffTraining']);
                    Route::get('hr/training/compliance', [HrExtrasController::class, 'compliance']);
                    Route::post('hr/staff/{membershipId}/appraisals', [HrExtrasController::class, 'createAppraisal']);
                    Route::patch('hr/appraisals/{id}', [HrExtrasController::class, 'updateAppraisal']);
                    Route::post('hr/appraisals/{id}/submit', [HrExtrasController::class, 'submitAppraisal']);
                    Route::get('hr/appraisals', [HrExtrasController::class, 'appraisals']);
                    Route::get('my/leave/balance', [HrExtrasController::class, 'myBalance']);
                    Route::get('my/training', [HrExtrasController::class, 'myTraining']);
                    Route::get('my/appraisals', [HrExtrasController::class, 'myAppraisals']);
                    Route::post('my/appraisals/{id}/acknowledge', [HrExtrasController::class, 'acknowledgeAppraisal']);
                    Route::get('hr/staff', [HrController::class, 'staff']);
                    Route::get('hr/staff/{membershipId}', [HrController::class, 'person']);
                    Route::get('hr/today', [HrController::class, 'day']);
                    Route::put('hr/staff/{membershipId}/profile', [HrController::class, 'upsertProfile']);
                    Route::get('hr/shifts', [HrController::class, 'shifts']);
                    Route::post('hr/shifts', [HrController::class, 'createShift']);
                    Route::post('hr/shifts/plan', [HrController::class, 'planShifts']);
                    Route::post('hr/shifts/{id}/cancel', [HrController::class, 'cancelShift']);
                    Route::get('hr/leave-requests', [HrController::class, 'leaveRequests']);
                    Route::post('hr/leave-requests/{id}/decision', [HrController::class, 'decideLeave']);
                    Route::get('hr/attendance', [HrController::class, 'attendance']);
                    Route::get('my/shifts', [HrController::class, 'myShifts']);
                    Route::get('my/leave', [HrController::class, 'myLeave']);
                    Route::post('my/leave', [HrController::class, 'requestLeave']);
                    Route::post('my/leave/{id}/cancel', [HrController::class, 'cancelLeave']);
                    Route::post('my/attendance', [HrController::class, 'clock']);
                    Route::get('my/attendance', [HrController::class, 'myAttendance']);
                });
                // ---- Phase 10: device enrolment and conflict review (normal login token; module: sync) ----
                Route::middleware('module:sync')->prefix('sync')->group(function () {
                    Route::post('devices', [SyncController::class, 'requestDevice']);
                    Route::get('my-devices', [SyncController::class, 'myDevices']);
                    Route::post('devices/{id}/token', [SyncController::class, 'issueToken']);
                    Route::get('devices', [SyncController::class, 'devices']);
                    Route::post('devices/{id}/approve', [SyncController::class, 'approve']);
                    Route::post('devices/{id}/revoke', [SyncController::class, 'revoke']);
                    Route::get('conflicts', [SyncController::class, 'conflicts']);
                    Route::post('conflicts/{id}/resolve', [SyncController::class, 'resolve']);
                });

                // ---- Phase 8: the facility's marketplace listing (module: marketplace) ----
                Route::middleware('module:marketplace')->group(function () {
                    Route::get('facilities/{facilityId}/marketplace-profile', [MarketplaceController::class, 'show']);
                    Route::put('facilities/{facilityId}/marketplace-profile', [MarketplaceController::class, 'upsert']);
                    Route::post('marketplace-profiles/{id}/submit', [MarketplaceController::class, 'submit']);
                    Route::post('marketplace-profiles/{id}/unpublish', [MarketplaceController::class, 'unpublish']);
                    Route::put('marketplace-profiles/{id}/online-booking', [MarketplaceController::class, 'onlineBooking']);
                    Route::post('marketplace-profiles/{id}/services', [MarketplaceController::class, 'addService']);
                    Route::patch('marketplace-profiles/{id}/services/{serviceId}', [MarketplaceController::class, 'updateService']);
                    Route::post('marketplace-profiles/{id}/providers', [MarketplaceController::class, 'addProvider']);
                    Route::patch('marketplace-profiles/{id}/providers/{providerId}', [MarketplaceController::class, 'updateProvider']);
                    Route::delete('marketplace-profiles/{id}/providers/{providerId}', [MarketplaceController::class, 'removeProvider']);
                    Route::get('marketplace-profiles/{id}/medicines', [MarketplaceController::class, 'medicines']);
                    Route::post('marketplace-profiles/{id}/medicines', [MarketplaceController::class, 'addMedicine']);
                    Route::delete('marketplace-profiles/{id}/medicines/{medicineId}', [MarketplaceController::class, 'removeMedicine']);
                    Route::get('marketplace/booking-requests', [MarketplaceController::class, 'requests']);
                    Route::post('marketplace/booking-requests/{id}/decision', [MarketplaceController::class, 'decide']);
                    Route::get('marketplace/booking-requests/{id}/patient-matches', [MarketplaceController::class, 'patientMatches']);
                    Route::post('marketplace/booking-requests/{id}/patient', [MarketplaceController::class, 'attach']);
                    Route::get('marketplace/booking-refunds', [MarketplaceController::class, 'refundsDue']);
                    Route::post('marketplace/booking-refunds/{paymentId}', [MarketplaceController::class, 'recordRefund']);
                    Route::get('patients/{id}/app-access', [PatientAppAccessController::class, 'show']);
                    Route::post('patients/{id}/app-access', [PatientAppAccessController::class, 'connect'])->middleware('throttle:20,1');
                    Route::delete('patients/{id}/app-access', [PatientAppAccessController::class, 'disconnect']);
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

// The TLS edge asks here before it obtains a certificate for a hostname. Not part of the public contract (not under /v1): it is authenticated
// by a shared secret and should be reachable only from the edge. Exists only where the central role runs.
if (Roles::central()) {
    Route::get('internal/domains/allowed', [\App\Http\Controllers\Api\V1\EdgeController::class, 'allowed'])->middleware('throttle:240,1');
}
