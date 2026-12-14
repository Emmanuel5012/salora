<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('death_records', function (Blueprint $t) {
            $t->timestamp('next_of_kin_notified_at')->nullable();
            $t->unsignedBigInteger('next_of_kin_notified_by')->nullable();
            $t->unsignedSmallInteger('next_of_kin_notified_count')->default(0);
        });

        // The doctor's medical certificate of cause of death, as data. It is NOT a civil registration: that is done with the authority, outside this system.
        Schema::create('death_certificates', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('death_record_id', 26);
            $t->char('patient_id', 26);
            $t->string('number', 30);
            $t->text('immediate_cause');                              // encrypted: the disease or condition directly leading to death
            $t->text('antecedent_cause')->nullable();                 // encrypted
            $t->text('underlying_cause')->nullable();                 // encrypted
            $t->string('underlying_code', 20)->nullable();            // ICD-10 code of the underlying cause, checked against the catalogue
            $t->text('contributing_conditions')->nullable();          // encrypted
            $t->string('manner', 24);                                 // natural|accident|suicide|homicide|undetermined|pending_investigation
            $t->boolean('coroner_referral_required')->default(false); // any manner other than natural
            $t->unsignedBigInteger('certified_by');
            $t->timestamp('certified_at');
            $t->char('active_key', 26)->nullable();                   // = death_record_id while the certificate stands, null once voided
            $t->timestamp('voided_at')->nullable();
            $t->unsignedBigInteger('voided_by')->nullable();
            $t->string('void_reason', 500)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number'], 'death_cert_number_uq');
            $t->unique('active_key', 'death_cert_one_standing_uq');
            $t->foreign(['organization_id', 'death_record_id'], 'death_cert_record_fk')->references(['organization_id', 'id'])->on('death_records')->restrictOnDelete();
        });

        Schema::create('mortuary_cases', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('death_record_id', 26);
            $t->char('patient_id', 26);
            $t->char('facility_id', 26);
            $t->string('tag_number', 30);                             // MORT-000001: the number on the body's tag
            $t->string('status', 10)->default('received');            // received|released|cancelled
            $t->string('location', 100)->nullable();                  // bay or shelf
            $t->text('belongings')->nullable();                       // encrypted: property received with the body
            $t->string('hold_reason', 12)->nullable();                // coroner|police|other while a hold stands
            $t->string('hold_note', 300)->nullable();
            $t->unsignedBigInteger('received_by');
            $t->timestamp('received_at');
            $t->timestamp('released_at')->nullable();
            $t->unsignedBigInteger('released_by')->nullable();
            $t->string('released_to_name')->nullable();
            $t->string('released_to_relationship', 60)->nullable();
            $t->text('released_to_id')->nullable();                   // encrypted: type and reference of the identity document shown
            $t->char('active_key', 26)->nullable();                   // = death_record_id until released or cancelled: one live case per death
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'tag_number'], 'mort_tag_uq');
            $t->unique('active_key', 'mort_one_live_uq');
            $t->index(['organization_id', 'facility_id', 'status'], 'mort_facility_ix');
            $t->foreign(['organization_id', 'death_record_id'], 'mort_death_fk')->references(['organization_id', 'id'])->on('death_records')->restrictOnDelete();
        });

        // Chain of custody for the body: every handling step is a new, immutable row.
        Schema::create('mortuary_events', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('case_id', 26);
            $t->string('event', 12);                                  // received|moved|hold|hold_lifted|released|cancelled
            $t->string('note', 500)->nullable();
            $t->unsignedBigInteger('actor_user_id');
            $t->timestamp('occurred_at')->useCurrent();
            $t->foreign(['organization_id', 'case_id'], 'mort_event_case_fk')->references(['organization_id', 'id'])->on('mortuary_cases')->restrictOnDelete();
        });
        AppendOnly::protect('mortuary_events');
    }

    public function down(): void
    {
        AppendOnly::unprotect('mortuary_events');
        foreach (['mortuary_events', 'mortuary_cases', 'death_certificates'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('death_records', fn (Blueprint $t) => $t->dropColumn(['next_of_kin_notified_at', 'next_of_kin_notified_by', 'next_of_kin_notified_count']));
    }
};
