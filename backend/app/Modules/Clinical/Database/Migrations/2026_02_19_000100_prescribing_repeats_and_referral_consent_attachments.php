<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $t) {
            $t->unsignedTinyInteger('repeats_allowed')->default(0);   // on the first prescription of a chain: how many repeats the prescriber authorized
            $t->unsignedTinyInteger('repeats_remaining')->default(0); // counted down on that first prescription
            $t->unsignedSmallInteger('repeat_interval_days')->nullable();
            $t->char('repeat_of_id', 26)->nullable();                 // the prescription this one repeats
            $t->char('repeat_root_id', 26)->nullable();               // the first of the chain
            $t->unsignedTinyInteger('repeat_number')->default(0);
            $t->unsignedBigInteger('repeat_issued_by')->nullable();
            $t->text('interaction_override_reason')->nullable();
            $t->unique('repeat_of_id', 'rx_repeat_once_uq');          // a prescription can be repeated only once: the next repeat repeats that one
        });

        Schema::table('referrals', function (Blueprint $t) {
            $t->string('consent_basis', 10)->nullable();              // consent|override: why the patient's information could be shared
            $t->text('consent_override_reason')->nullable();          // encrypted
            $t->unique(['organization_id', 'id'], 'referral_org_id_uq'); // so other tables can reference a referral with the tenant key
        });

        Schema::create('referral_attachments', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('referral_id', 26);
            $t->string('original_name', 200);
            $t->string('mime', 60);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->string('storage_path');
            $t->unsignedBigInteger('uploaded_by');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'referral_id'], 'refatt_referral_ix');
            $t->foreign(['organization_id', 'referral_id'], 'refatt_referral_fk')->references(['organization_id', 'id'])->on('referrals')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_attachments');
        Schema::table('referrals', function (Blueprint $t) {
            $t->dropUnique('referral_org_id_uq');
            $t->dropColumn(['consent_basis', 'consent_override_reason']);
        });
        Schema::table('prescriptions', function (Blueprint $t) {
            $t->dropUnique('rx_repeat_once_uq');
            $t->dropColumn(['repeats_allowed', 'repeats_remaining', 'repeat_interval_days', 'repeat_of_id', 'repeat_root_id', 'repeat_number', 'repeat_issued_by', 'interaction_override_reason']);
        });
    }
};
