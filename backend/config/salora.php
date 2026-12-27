<?php

/*
|--------------------------------------------------------------------------
| Salora platform configuration
|--------------------------------------------------------------------------
| Permission catalogue and role templates. Permissions are global names;
| roles are created per organization from the templates below (Spatie teams).
| Permissions for modules that are not built yet are listed so that role
| templates are stable; they have no effect until their module ships.
*/

$all = [
    // Organization / facilities / people (Phase 1)
    'organization.view', 'organization.update',
    'facilities.view', 'facilities.manage', 'facilities.access_all',
    'departments.view', 'departments.manage',
    'users.view', 'users.manage',
    'roles.view', 'roles.manage',
    'audit.view', 'audit.review_break_glass',
    'break_glass.use', 'access_grants.manage',
    'subscriptions.view',
    // Patients / scheduling (Phase 2)
    'patients.view', 'patients.register', 'patients.update', 'patients.merge', 'patients.view_identifiers', 'patients.reverse_death', 'messaging.manage', 'mortuary.manage',
    'patient-history.view', 'patient-history.manage',
    'appointments.view', 'appointments.manage', 'queues.manage',
    // Clinical (Phase 3)
    'clinical-notes.view', 'clinical-notes.write', 'clinical-notes.sign',
    'diagnoses.view', 'diagnoses.modify',
    'vitals.record', 'prescriptions.write', 'prescriptions.view', 'nursing.manage', 'encounters.manage', 'referrals.manage',
    // Lab / radiology (Phase 4)
    'lab-requests.create', 'lab-results.view', 'lab-results.enter', 'lab-results.verify', 'lab-results.release',
    'lab-tests.manage', 'lab-samples.collect', 'lab-samples.manage', 'lab-qc.manage', 'critical-results.acknowledge',
    'radiology.manage', 'radiology.report', 'imaging-services.manage', 'imaging-requests.create', 'imaging-results.view',
    // Pharmacy / inventory (Phase 5)
    'prescriptions.dispense', 'pharmacy.manage', 'inventory.view', 'inventory.manage', 'inventory.adjust',
    'procurement.manage', 'procurement.approve', 'formulary.manage',
    // Finance / insurance (Phase 6)
    'billing.view', 'billing.manage', 'payments.take', 'refunds.approve', 'finance.reports',
    'insurance.manage',
    'marketplace.manage',
    'sync.devices.manage', 'sync.conflicts.resolve',
    // Deployment and domains (Phase 12, delivery phase 1)
    'deployment.view', 'domains.view', 'domains.manage', 'integrations.view', 'integrations.manage',
    // Operations (Phase 7)
    'admissions.manage', 'emergency.manage', 'theatre.manage', 'hr.manage',
    // Reporting
    'reports.view',
];

$clinicalRead = ['patients.view', 'patient-history.view', 'clinical-notes.view', 'diagnoses.view', 'lab-results.view', 'appointments.view', 'prescriptions.view'];

return [

    'permissions' => $all,

    // '*' = every permission in the catalogue.
    'role_templates' => [
        'Organization Owner' => ['*'],
        'Hospital Administrator' => array_values(array_diff($all, ['clinical-notes.write', 'clinical-notes.sign', 'diagnoses.modify', 'prescriptions.write', 'patient-history.manage', 'encounters.manage', 'referrals.manage', 'vitals.record', 'nursing.manage',
            // Administrators run the hospital; they do not read clinical content.
            'clinical-notes.view', 'patient-history.view', 'diagnoses.view', 'prescriptions.view', 'lab-results.view',
            'lab-requests.create', 'lab-results.enter', 'lab-results.verify', 'lab-results.release', 'lab-samples.collect', 'lab-samples.manage', 'lab-qc.manage',
            'prescriptions.dispense', 'pharmacy.manage', 'inventory.adjust', 'procurement.manage',
            'critical-results.acknowledge', 'imaging-requests.create', 'imaging-results.view', 'radiology.manage', 'radiology.report',
            // Triage, surgical consent and the safety checklist are clinical acts.
            'emergency.manage', 'theatre.manage', 'sync.conflicts.resolve'])),
        'Facility Manager' => ['organization.view', 'facilities.view', 'facilities.manage', 'marketplace.manage', 'procurement.approve', 'departments.view', 'departments.manage',
            'users.view', 'appointments.view', 'appointments.manage', 'reports.view', 'inventory.view'],
        'Medical Director' => array_merge($clinicalRead, ['organization.view', 'facilities.view', 'departments.view', 'users.view',
            'audit.view', 'audit.review_break_glass', 'reports.view', 'facilities.access_all', 'patients.reverse_death']),
        'Department Head' => array_merge($clinicalRead, ['facilities.view', 'departments.view', 'users.view', 'reports.view', 'appointments.manage']),
        'Doctor' => array_merge($clinicalRead, ['mortuary.manage', 'clinical-notes.write', 'clinical-notes.sign', 'diagnoses.modify', 'vitals.record',
            'prescriptions.write', 'encounters.manage', 'referrals.manage', 'lab-requests.create', 'lab-results.release', 'critical-results.acknowledge', 'imaging-requests.create', 'imaging-results.view', 'patient-history.manage', 'queues.manage', 'break_glass.use', 'facilities.view', 'departments.view',
            'admissions.manage', 'emergency.manage', 'theatre.manage', 'sync.conflicts.resolve']),
        'Nurse' => ['mortuary.manage', 'patients.view', 'prescriptions.view', 'lab-samples.collect', 'critical-results.acknowledge', 'encounters.manage', 'patient-history.view', 'patient-history.manage', 'queues.manage', 'clinical-notes.view', 'vitals.record', 'nursing.manage', 'appointments.view',
            'lab-results.view', 'break_glass.use', 'facilities.view', 'departments.view', 'admissions.manage', 'emergency.manage', 'theatre.manage', 'sync.conflicts.resolve'],
        'Receptionist' => ['patients.view', 'patients.view_identifiers', 'patients.register', 'patients.update', 'appointments.view', 'appointments.manage', 'sync.conflicts.resolve',
            'queues.manage', 'facilities.view', 'departments.view'],
        'Pharmacist' => ['patients.view', 'prescriptions.view', 'patient-history.view', 'prescriptions.dispense', 'pharmacy.manage', 'inventory.view', 'inventory.manage',
            'inventory.adjust', 'procurement.manage', 'formulary.manage',
            'facilities.view', 'departments.view'],
        'Laboratory Scientist' => ['patients.view', 'lab-requests.create', 'lab-results.view', 'lab-results.enter', 'lab-results.verify',
            'lab-tests.manage', 'lab-samples.collect', 'lab-samples.manage', 'lab-qc.manage', 'critical-results.acknowledge',
            'inventory.view', 'facilities.view', 'departments.view'],
        'Radiologist' => ['patients.view', 'radiology.manage', 'radiology.report', 'imaging-services.manage', 'imaging-results.view', 'facilities.view', 'departments.view'],
        'Accountant' => ['billing.view', 'billing.manage', 'finance.reports', 'refunds.approve', 'reports.view', 'facilities.view'],
        'Cashier' => ['billing.view', 'payments.take', 'facilities.view'],
        'Human Resources Officer' => ['hr.manage', 'users.view', 'departments.view', 'facilities.view'],
        'Inventory Manager' => ['inventory.view', 'inventory.manage', 'inventory.adjust', 'procurement.manage', 'facilities.view'],
        'Insurance Officer' => ['insurance.manage', 'billing.view', 'patients.view', 'patients.view_identifiers', 'facilities.view'],
    ],

    // Roles that may act across every facility of the organization without per-facility assignment.
    'org_wide_role_permission' => 'facilities.access_all',

    // Platform staff are NOT tenant members. These abilities govern platform endpoints only and
    // never grant access to hospital clinical data.
    'platform_roles' => [
        'super_admin' => ['*'],
        'platform_admin' => ['platform.organizations.view', 'platform.organizations.manage', 'platform.plans.manage',
            'platform.subscriptions.manage', 'platform.modules.manage', 'platform.marketplace.manage', 'platform.domains.view', 'platform.domains.manage', 'platform.deployments.manage', 'platform.integrations.manage'],
        'support_admin' => ['platform.organizations.view', 'platform.access_grants.request', 'platform.domains.view'],
        'platform_finance_admin' => ['platform.organizations.view', 'platform.plans.manage', 'platform.subscriptions.manage'],
        'security_admin' => ['platform.organizations.view', 'platform.audit.view', 'platform.access_grants.review'],
        'integration_admin' => ['platform.organizations.view', 'platform.integrations.manage', 'platform.domains.view', 'platform.deployments.manage'],
    ],

    // What this deployment is and does (documentation/DEPLOYMENT_ARCHITECTURE.md). One codebase for every model.
    'deployment' => [
        'model' => env('SALORA_DEPLOYMENT_MODEL', 'shared_saas'),     // shared_saas | dedicated_cloud | on_premises
        'instance' => env('SALORA_INSTANCE_ID'),
        // hms = the hospital system; central = marketplace, integration hub, domain registry, platform administration.
        'roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('SALORA_ROLES', 'hms,central'))))),
        // Hosts that are this platform's own (exact names, or *.suffix). With enforcement on, any other Host must be an ACTIVE tenant domain.
        'platform_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('SALORA_PLATFORM_HOSTS', ''))))),
        'enforce_hosts' => (bool) env('SALORA_ENFORCE_HOSTS', false),
    ],

    'domains' => [
        // Where a customer domain must point: a CNAME target for a subdomain, or addresses for an apex domain (a deployment environment can override).
        'edge_hostname' => env('SALORA_EDGE_HOSTNAME'),
        'edge_addresses' => array_values(array_filter(array_map('trim', explode(',', (string) env('SALORA_EDGE_ADDRESSES', ''))))),
        'txt_prefix' => '_salora-verification',
        'verification_ttl_days' => 7,
        // A removed hostname cannot be claimed by another organization for this long.
        'cooling_off_days' => 30,
        'max_per_organization' => 10,
        // Never registrable as a customer domain (the platform's own and reserved names). Platform hosts are refused as well.
        'blocked_suffixes' => ['localhost', 'local', 'localdomain', 'internal', 'invalid', 'test', 'example', 'onion', 'arpa'],
        // Certificate warnings (days before expiry).
        'certificate_warn_days' => [30, 14, 7],
    ],

    // The edge (TLS-terminating proxy) asks whether it may issue a certificate for a hostname. It proves who it is with this shared secret.
    'edge' => ['shared_secret' => env('EDGE_SHARED_SECRET')],

    // The hospital-side connector (outbound only): `php artisan connector:run`. Set these in a hospital's own deployment, never in the hub's.
    'connector' => [
        'central_url' => env('CONNECTOR_CENTRAL_URL'),             // e.g. https://hub.example.ng/integration/v1
        'client_id' => env('CONNECTOR_CLIENT_ID'),
        'client_secret' => env('CONNECTOR_CLIENT_SECRET'),
        'allow_insecure_http' => (bool) env('CONNECTOR_ALLOW_INSECURE_HTTP', false),   // only for a local test harness
        'handler' => env('CONNECTOR_HANDLER', \App\Modules\Integration\Connector\ManualReviewHandler::class),
        'client_class' => env('CONNECTOR_CLIENT'),
        'software_version' => env('CONNECTOR_SOFTWARE_VERSION', '1.0.0'),
    ],

    // The integration gateway (/integration/v1): documentation/INTEGRATION_API.md.
    'integration' => [
        'require_https' => (bool) env('INTEGRATION_REQUIRE_HTTPS', env('APP_ENV') === 'production'),
        'token_ttl_seconds' => 600,
        // Peer addresses of the TLS-terminating proxies trusted to report a client certificate fingerprint. Empty: the header is never trusted.
        'mtls_trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('INTEGRATION_MTLS_PROXIES', ''))))),
        'mtls_header' => 'X-Client-Cert-Fingerprint',
        'rate_limit_per_minute' => (int) env('INTEGRATION_RATE_LIMIT', 300),
        'token_rate_limit_per_minute' => 20,
        'signature_tolerance_seconds' => 300,
        'idempotency_ttl_days' => 7,
        'retry_minutes' => [1, 2, 4, 8, 16, 32, 60],     // then hourly
        'give_up_after_hours' => 24,
        'heartbeat_degraded_minutes' => 5,
        'heartbeat_offline_minutes' => 15,
        'pull_redeliver_after_minutes' => 5,             // a pulled event not acknowledged by then is offered again
        'max_body_bytes' => 1048576,
        'webhook_timeout_seconds' => 10,
    ],

    // Appointment policy. max_reschedules null = no limit; a hospital sets SCHEDULING_MAX_RESCHEDULES to cap how often one appointment may be moved.
    'scheduling' => [
        'max_reschedules' => env('SCHEDULING_MAX_RESCHEDULES') !== null && env('SCHEDULING_MAX_RESCHEDULES') !== '' ? (int) env('SCHEDULING_MAX_RESCHEDULES') : null,
    ],

    // Prescribing policy. A prescription can be verified and dispensed only until valid_until.
    'prescribing' => [
        'validity_days' => (int) env('PRESCRIPTION_VALIDITY_DAYS', 30),
    ],

    // Email and SMS. email_driver: 'mail' (Laravel's mailer, see MAIL_*) or 'log'. sms_driver: 'http' (a gateway that accepts a JSON POST) or 'log'.
    // 'log' records the message in the application log and marks it logged, not sent. Neither real driver has been run against a live service.
    'messaging' => [
        'email_driver' => env('MESSAGING_EMAIL_DRIVER', 'mail'),
        'sms_driver' => env('MESSAGING_SMS_DRIVER', 'log'),
        'sms_gateway_url' => env('SMS_GATEWAY_URL', ''),
        'sms_gateway_token' => env('SMS_GATEWAY_TOKEN', ''),
        'max_attempts' => (int) env('MESSAGING_MAX_ATTEMPTS', 5),
    ],

    // Theatre. A patient needs this Aldrete score (0-10) before leaving recovery unless a reason is recorded for leaving sooner.
    'theatre' => [
        'recovery_min_score' => (int) env('THEATRE_RECOVERY_MIN_SCORE', 9),
    ],

    // Over-the-counter sales. A sale can be voided by pharmacy staff for this many hours after it was made (older ones need the invoice/finance route).
    // With void_requires_other_person, the person who made the sale cannot be the one who voids it.
    'pharmacy' => [
        'otc_void_window_hours' => (int) env('PHARMACY_OTC_VOID_WINDOW_HOURS', 24),
        'void_requires_other_person' => filter_var(env('PHARMACY_VOID_REQUIRES_OTHER_PERSON', false), FILTER_VALIDATE_BOOLEAN),
        // A discount above this share of the sale needs a supervisor's confirmation; so does every void when void_requires_supervisor is on.
        'discount_approval_percent' => (int) env('PHARMACY_DISCOUNT_APPROVAL_PERCENT', 10),
        'void_requires_supervisor' => filter_var(env('PHARMACY_VOID_REQUIRES_SUPERVISOR', false), FILTER_VALIDATE_BOOLEAN),
        // With this on, a counter sale can only be rung up while the seller has an open cash shift at that facility.
        'require_open_shift' => filter_var(env('PHARMACY_REQUIRE_OPEN_SHIFT', false), FILTER_VALIDATE_BOOLEAN),
        // VAT on counter sales. 0 (the default) means none: medicines are generally VAT-exempt in Nigeria.
        'vat_percent' => (float) env('PHARMACY_VAT_PERCENT', 0),
    ],

    // Finance. VAT is OFF (rate 0) unless a rate is set. It applies to lines in the listed categories only (medical services and medicines are generally
    // exempt in Nigeria, so the default list is empty); it is added on top of the discounted line total and posted to the VAT payable account.
    'finance' => [
        'vat_percent' => (float) env('FINANCE_VAT_PERCENT', 0),
        'vat_categories' => array_values(array_filter(array_map('trim', explode(',', (string) env('FINANCE_VAT_CATEGORIES', ''))))),
    ],

    // Insurance claims. A rejected claim can be resubmitted (as a new claim that points back at it) at most this many times down a chain.
    'insurance' => [
        'max_resubmissions' => (int) env('INSURANCE_MAX_RESUBMISSIONS', 2),
    ],

    'lab' => [
        // Results must be verified by someone other than the person who entered them. Policy switch for very small labs.
        'require_second_person' => true,
        // Patient results need a PASSING quality-control run for the parameter at the facility within this window.
        // 'qc_required' => false disables the requirement (a failed latest QC run always blocks).
        'qc_required' => true,
        'qc_max_age_hours' => 24,
        // A numeric result is compared with the same patient's last VERIFIED value within this many days when the parameter has a delta limit.
        'delta_window_days' => (int) env('LAB_DELTA_WINDOW_DAYS', 30),
        // Auto-verification (no second person) is OFF unless this is switched on, and then applies only to tests the laboratory marked auto_verify. Policy decision for the hospital.
        'auto_verification' => filter_var(env('LAB_AUTO_VERIFICATION', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Public marketplace. Nigeria only: states are Nigeria's 36 plus the FCT, phones are Nigerian mobile numbers, currency is NGN.
    // A demo organization (salora:seed-demo) is suspended this many hours after it is created or extended.
    // history_days: how many days before today are filled with invented visits, bills and payments, so that its reports have something to show.
    // history_seconds: after so long the rest of those days is left for the next load. The website's hosting ends a request after 230 seconds.
    'demo' => ['lifetime_hours' => (int) env('DEMO_LIFETIME_HOURS', 72), 'history_days' => (int) env('DEMO_HISTORY_DAYS', 56), 'history_seconds' => (int) env('DEMO_HISTORY_SECONDS', 75)],

    'marketplace' => [
        'states' => ['Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno', 'Cross River', 'Delta', 'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT', 'Gombe', 'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi', 'Kwara', 'Lagos', 'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto', 'Taraba', 'Yobe', 'Zamfara'],
        'facility_types' => ['hospital', 'clinic', 'pharmacy', 'laboratory', 'diagnostic', 'dental', 'other'],
        'service_categories' => ['consultation', 'diagnostics', 'laboratory', 'imaging', 'pharmacy', 'dental', 'maternity', 'surgery', 'emergency', 'other'],
        'notice_version' => 'v2',
        // At most this many booking requests per phone number per facility per day.
        'max_requests_per_phone_per_day' => 3,
        // ... and this many in total per facility per day, so a flood cannot bury real requests.
        'max_requests_per_facility_per_day' => 100,
        'request_ttl_days' => 14,
        // Public booking submissions per visitor address. Raise only in a test harness.
        'booking_rate_per_hour' => (int) env('MARKETPLACE_BOOKING_RATE_PER_HOUR', 5),
        'lookup_rate_per_minute' => (int) env('MARKETPLACE_LOOKUP_RATE_PER_MINUTE', 10),   // status look-ups, cancels and reschedules by reference + phone, per IP
        'booking_rate_per_minute' => (int) env('MARKETPLACE_BOOKING_RATE_PER_MINUTE', 2),
        // Personal details on closed requests are erased after this many days.
        'purge_after_days' => 90,
    ],

    // Offline synchronisation (see documentation/OFFLINE_SYNCHRONIZATION.md).
    'sync' => [
        'max_offline_hours' => 72,          // a device silent for longer must discard local data and re-sync
        'max_clock_skew_seconds' => 300,
        'max_batch' => 50,
        // Feed rows younger than this are not served yet: a transaction that commits late must not be skipped by a device that already read past it.
        // (A transaction running longer than this could still be missed; none of the synchronised writes are that slow.)
        'feed_lag_seconds' => 5,
        'max_devices_per_user' => 3,
        'token_days' => 30,
        'retain_days' => 5,                 // change-feed rows older than this are pruned (must exceed max_offline_hours)
    ],

    'finance' => [
        'currency' => 'NGN',
        // Discounts above this share of the subtotal need someone holding refunds.approve.
        'discount_approval_percent' => 10,
        // Online payments are OFF unless an operator enables a gateway. No provider adapter ships; 'generic' is a signed-webhook reference.
        'gateway' => env('FINANCE_GATEWAY'),
        'webhook_secret' => env('FINANCE_WEBHOOK_SECRET'),
        'gateways' => ['generic' => \App\Modules\Finance\Gateways\SignedWebhookGateway::class, 'paystack' => \App\Modules\Finance\Gateways\PaystackGateway::class],
        'paystack_secret' => env('PAYSTACK_SECRET_KEY'),
    ],

    // Patient accounts: the marketplace website after signing in, and the patient app.
    'patient_portal' => [
        'token_days' => 14,                 // how long a phone or browser stays signed in
        'minimum_age' => 18,
        'connect_code_minutes' => 10,       // the code a patient shows at the desk
        'max_open_bookings' => 5,           // bookings one account may have waiting or coming up
        'payment_window_minutes' => 30,     // an unpaid time is given back after this
        'min_lead_minutes' => 60,           // the soonest time that can be picked online
        'max_days_ahead' => 60,
        'site_url' => env('MARKETPLACE_SITE_URL'),   // where the payment provider sends people back to
    ],

    'auth' => [
        'max_failed_logins' => 5,
        'lockout_minutes' => 15,
        'token_ttl_minutes' => 480,
        'mfa_pending_ttl_minutes' => 10,
        'access_grant_max_hours' => 24,
        'break_glass_max_hours' => 4,
        'justification_min_length' => 20,
    ],

    // Modules every organization always has.
    'core_modules' => ['identity', 'facilities', 'audit'],
];
