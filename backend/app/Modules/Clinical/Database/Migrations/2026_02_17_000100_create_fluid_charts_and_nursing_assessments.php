<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fluid_entries', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('encounter_id', 26);
            $t->char('patient_id', 26);
            $t->string('direction', 6);                               // intake|output
            $t->string('kind', 12);                                   // oral|iv|enteral|blood|other  /  urine|drain|vomit|stool|other
            $t->unsignedSmallInteger('volume_ml');
            $t->string('note', 200)->nullable();
            $t->timestamp('recorded_at');
            $t->unsignedBigInteger('recorded_by');
            $t->boolean('entered_in_error')->default(false);
            $t->string('error_reason', 300)->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'patient_id', 'recorded_at'], 'fluid_patient_time_ix');
            $t->foreign(['organization_id', 'encounter_id'], 'fluid_encounter_fk')->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
            $t->foreign(['organization_id', 'patient_id'], 'fluid_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });

        Schema::create('nursing_assessments', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('encounter_id', 26);
            $t->char('patient_id', 26);
            $t->string('tool', 8);                                    // braden|morse|gcs|pain
            $t->json('items');                                        // the individual answers, so the score can be re-checked
            $t->unsignedTinyInteger('score');
            $t->string('band', 40)->nullable();                       // the published band for the score
            $t->text('note')->nullable();                             // encrypted
            $t->timestamp('assessed_at');
            $t->unsignedBigInteger('assessed_by');
            $t->boolean('entered_in_error')->default(false);
            $t->string('error_reason', 300)->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'patient_id', 'tool', 'assessed_at'], 'nassess_patient_tool_ix');
            $t->foreign(['organization_id', 'encounter_id'], 'nassess_encounter_fk')->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
            $t->foreign(['organization_id', 'patient_id'], 'nassess_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_assessments');
        Schema::dropIfExists('fluid_entries');
    }
};
