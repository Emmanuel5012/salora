<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurers', function (Blueprint $t) {
            $t->boolean('requires_preauth')->default(false);          // a claim needs an approved pre-authorization
            $t->unsignedSmallInteger('filing_days')->nullable();      // claims must be filed within this many days of the invoice being issued; null = no limit
        });

        Schema::create('pre_authorizations', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26);
            $t->char('patient_id', 26);
            $t->char('policy_id', 26);
            $t->char('insurer_id', 26);
            $t->string('number', 30);
            $t->text('description');                                  // encrypted: the planned service, which is clinical
            $t->unsignedBigInteger('estimated_minor');
            $t->string('status', 10)->default('requested');           // requested|approved|declined|cancelled (an approval past valid_until is shown as expired)
            $t->string('authorization_code', 60)->nullable();
            $t->unsignedBigInteger('approved_minor')->nullable();
            $t->date('valid_until')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number'], 'preauth_number_uq');
            $t->index(['organization_id', 'patient_id'], 'preauth_patient_ix');
            $t->index(['organization_id', 'status'], 'preauth_status_ix');
            $t->foreign(['organization_id', 'patient_id'], 'preauth_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
            $t->foreign(['organization_id', 'policy_id'], 'preauth_policy_fk')->references(['organization_id', 'id'])->on('patient_policies')->restrictOnDelete();
            $t->foreign(['organization_id', 'insurer_id'], 'preauth_insurer_fk')->references(['organization_id', 'id'])->on('insurers')->restrictOnDelete();
        });

        Schema::table('claims', function (Blueprint $t) {
            $t->char('pre_authorization_id', 26)->nullable();
            $t->char('resubmission_of', 26)->nullable();              // the rejected claim this one tries again
            $t->char('resubmitted_as', 26)->nullable();               // set on the rejected claim once it has been tried again
            $t->string('resubmission_note', 500)->nullable();
            $t->unsignedTinyInteger('resubmission_count')->default(0);
            $t->index(['organization_id', 'pre_authorization_id'], 'claim_preauth_ix');
            $t->unique('resubmission_of', 'claim_resubmit_once_uq'); // a rejected claim can be resubmitted only once, enforced by the database
        });
    }

    public function down(): void
    {
        Schema::table('claims', function (Blueprint $t) {
            $t->dropUnique('claim_resubmit_once_uq');
            $t->dropIndex('claim_preauth_ix');
            $t->dropColumn(['pre_authorization_id', 'resubmission_of', 'resubmitted_as', 'resubmission_note', 'resubmission_count']);
        });
        Schema::dropIfExists('pre_authorizations');
        Schema::table('insurers', fn (Blueprint $t) => $t->dropColumn(['requires_preauth', 'filing_days']));
    }
};
