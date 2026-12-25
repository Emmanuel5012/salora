<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patient accounts for the marketplace website and the patient app.
 *  - patient_accounts belongs to no organization: one person, one account, many hospitals.
 *  - patient_account_links is the ONLY thing that opens a hospital record to an account. Staff create it, with the person in front of them.
 *  - booking_requests gains an account and a held slot; booking_payments is money paid online for a booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_accounts', function (Blueprint $t) {
            $t->id();                                                // numeric: Sanctum's token table points at numeric keys
            $t->char('public_id', 26)->unique();
            $t->string('email')->unique();                           // lower case; the sign-in name
            $t->text('first_name');                                  // encrypted
            $t->text('last_name');                                   // encrypted
            $t->text('phone');                                       // encrypted
            $t->char('phone_hash', 64)->index();
            $t->text('date_of_birth');                               // encrypted
            $t->string('sex', 10);
            $t->string('password');
            $t->string('status', 10)->default('active');             // active|closed
            $t->timestamp('consent_at');
            $t->string('notice_version', 10);
            $t->unsignedSmallInteger('failed_login_count')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        // A short-lived code the person reads out at the desk; staff type it on the person's own record after checking who they are.
        Schema::create('patient_connect_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('patient_account_id')->constrained('patient_accounts')->cascadeOnDelete();
            $t->char('code_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('patient_account_links', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->unsignedBigInteger('patient_account_id');
            $t->char('patient_id', 26);
            $t->unsignedBigInteger('linked_by');
            $t->timestamps();
            $t->unique(['organization_id', 'patient_account_id'], 'pal_account_uq');
            $t->index(['organization_id', 'patient_id'], 'pal_patient_ix');
            $t->foreign('patient_account_id', 'pal_account_fk')->references('id')->on('patient_accounts')->cascadeOnDelete();
            $t->foreign(['organization_id', 'patient_id'], 'pal_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });

        Schema::table('booking_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('patient_account_id')->nullable()->index('br_account_ix');
            $t->char('slot_id', 26)->nullable()->index('br_slot_ix');
            $t->dateTime('slot_starts_at')->nullable();              // UTC, copied from the slot when it was taken
            $t->dateTime('slot_ends_at')->nullable();
            $t->timestamp('pay_before')->nullable();                 // status 'unpaid': the slot is given back after this
            $t->unsignedBigInteger('price_minor')->nullable();       // what the hospital asked to be paid online, at the time of booking
            $t->char('appointment_id', 26)->nullable();              // set when staff attach the booking to a patient record
        });

        Schema::table('marketplace_profiles', function (Blueprint $t) {
            $t->boolean('online_booking')->default(false);           // the hospital chose to let patients pick from its open times
            $t->string('settlement_account', 60)->nullable();        // the hospital's own account at the payment provider; set by the platform only
        });
        Schema::table('marketplace_services', function (Blueprint $t) {
            $t->unsignedBigInteger('online_price_minor')->nullable(); // exact amount to pay online when booking; null = pay at the hospital
        });
        Schema::table('marketplace_providers', function (Blueprint $t) {
            $t->char('membership_id', 26)->nullable();               // which staff member this card is, so their open times can carry their name
        });

        Schema::create('booking_payments', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('booking_request_id', 26);
            $t->string('gateway', 30);
            $t->string('reference', 64)->unique();
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3)->default('NGN');
            $t->string('status', 15)->default('pending');            // pending|succeeded|failed|needs_review|refund_due|refunded
            $t->string('checkout_url', 500)->nullable();
            $t->string('gateway_event_id', 100)->nullable();
            $t->string('note', 300)->nullable();
            $t->boolean('in_ledger')->default(false);                // posted as money held for a patient
            $t->char('deposit_id', 26)->nullable();                  // became a patient deposit when the booking met a patient record
            $t->timestamp('completed_at')->nullable();
            $t->string('refund_reference', 100)->nullable();
            $t->unsignedBigInteger('refunded_by')->nullable();
            $t->timestamp('refunded_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'booking_request_id'], 'bp_booking_ix');
            $t->foreign(['organization_id', 'booking_request_id'], 'bp_booking_fk')->references(['organization_id', 'id'])->on('booking_requests')->restrictOnDelete();
        });

        // A clinician releases one test to the patient. The release names the verification it was based on, so a later correction hides the result again.
        Schema::create('lab_result_releases', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('request_item_id', 26);
            $t->char('verification_id', 26);
            $t->text('message')->nullable();                         // encrypted; words for the patient
            $t->unsignedBigInteger('released_by');
            $t->timestamp('released_at');
            $t->unique(['organization_id', 'verification_id'], 'lrr_verification_uq');
            $t->index(['organization_id', 'request_item_id'], 'lrr_item_ix');
            $t->foreign(['organization_id', 'request_item_id'], 'lrr_item_fk')->references(['organization_id', 'id'])->on('lab_request_items')->restrictOnDelete();
        });

        $this->grantRelease();
    }

    /** Hospitals that already exist get the new permission on the two template roles that hold it (new hospitals get it from config). */
    private function grantRelease(): void
    {
        if (! Schema::hasTable('roles')) {
            return;                                                  // a fresh database: the permission tables come later and are filled from config
        }
        $roles = DB::table('roles')->whereIn('name', ['Organization Owner', 'Doctor'])->where('guard_name', 'web')->pluck('id');
        if ($roles->isEmpty()) {
            return;
        }
        $permission = DB::table('permissions')->where('name', 'lab-results.release')->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => 'lab-results.release', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($roles as $role) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_result_releases');
        Schema::dropIfExists('booking_payments');
        Schema::table('marketplace_providers', fn (Blueprint $t) => $t->dropColumn('membership_id'));
        Schema::table('marketplace_services', fn (Blueprint $t) => $t->dropColumn('online_price_minor'));
        Schema::table('marketplace_profiles', fn (Blueprint $t) => $t->dropColumn(['online_booking', 'settlement_account']));
        Schema::table('booking_requests', function (Blueprint $t) {
            $t->dropIndex('br_account_ix');
            $t->dropIndex('br_slot_ix');
            $t->dropColumn(['patient_account_id', 'slot_id', 'slot_starts_at', 'slot_ends_at', 'pay_before', 'price_minor', 'appointment_id']);
        });
        foreach (['patient_account_links', 'patient_connect_codes', 'patient_accounts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
