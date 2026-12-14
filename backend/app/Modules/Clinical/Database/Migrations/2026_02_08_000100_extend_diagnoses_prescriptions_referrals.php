<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encounter_diagnoses', function (Blueprint $t) {
            $t->string('status_reason', 500)->nullable();            // why it was ruled out / resolved / entered in error
            $t->unsignedBigInteger('status_changed_by')->nullable();
            $t->timestamp('status_changed_at')->nullable();
            $t->index(['organization_id', 'patient_id', 'status'], 'diag_patient_status_ix');
        });

        Schema::table('prescriptions', function (Blueprint $t) {
            $t->string('prescription_number', 30)->nullable();       // null on prescriptions issued before numbers existed
            $t->timestamp('valid_until')->nullable();                // null = no expiry recorded (older prescriptions)
            $t->char('replaces_prescription_id', 26)->nullable();    // set when this prescription is a revision of another
            $t->text('duplicate_override_reason')->nullable();
            $t->unique(['organization_id', 'prescription_number'], 'rx_number_uq');
        });

        Schema::table('referrals', function (Blueprint $t) {
            $t->string('referral_number', 30)->nullable();
            $t->string('status_reason', 500)->nullable();            // required for declined / cancelled
            $t->text('outcome')->nullable();                         // encrypted; the receiving side's findings, required to complete
            $t->unsignedBigInteger('responded_by')->nullable();      // who accepted or declined
            $t->timestamp('responded_at')->nullable();
            $t->timestamp('closed_at')->nullable();                  // completed, declined or cancelled
            $t->unique(['organization_id', 'referral_number'], 'referral_number_uq');
            $t->index(['organization_id', 'to_facility_id', 'status'], 'referral_incoming_ix');
        });
    }

    public function down(): void
    {
        Schema::table('referrals', function (Blueprint $t) {
            $t->dropIndex('referral_incoming_ix');
            $t->dropUnique('referral_number_uq');
            $t->dropColumn(['referral_number', 'status_reason', 'outcome', 'responded_by', 'responded_at', 'closed_at']);
        });
        Schema::table('prescriptions', function (Blueprint $t) {
            $t->dropUnique('rx_number_uq');
            $t->dropColumn(['prescription_number', 'valid_until', 'replaces_prescription_id', 'duplicate_override_reason']);
        });
        Schema::table('encounter_diagnoses', function (Blueprint $t) {
            $t->dropIndex('diag_patient_status_ix');
            $t->dropColumn(['status_reason', 'status_changed_by', 'status_changed_at']);
        });
    }
};
