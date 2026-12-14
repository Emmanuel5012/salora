<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('death_records', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('patient_id', 26);
            $t->char('facility_id', 26);                              // where the death was recorded
            $t->char('encounter_id', 26)->nullable();
            $t->char('admission_id', 26)->nullable();
            $t->char('ed_visit_id', 26)->nullable();
            $t->timestamp('died_at');
            $t->string('place', 12);                                  // ward|ed|clinic|home|in_transit|other
            $t->text('cause_of_death')->nullable();                   // encrypted; the certifying doctor's statement, not a coded cause
            $t->unsignedBigInteger('certified_by');                   // the doctor who recorded it
            $t->char('active_key', 26)->nullable();                   // = patient_id while the record stands, null once reversed: one standing record per patient
            $t->timestamp('reversed_at')->nullable();
            $t->unsignedBigInteger('reversed_by')->nullable();
            $t->string('reversal_reason', 500)->nullable();
            $t->json('effects')->nullable();                          // what recording it closed or cancelled (counts only)
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique('active_key', 'death_one_standing_uq');
            $t->index(['organization_id', 'patient_id'], 'death_patient_ix');
            $t->foreign(['organization_id', 'patient_id'], 'death_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('death_records');
    }
};
