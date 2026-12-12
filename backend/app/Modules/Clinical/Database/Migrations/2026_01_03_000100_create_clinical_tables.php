<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function base(Blueprint $table): void
    {
        $table->char('id', 26)->primary();
        $table->char('organization_id', 26);
    }

    private function patientFk(Blueprint $table): void
    {
        $table->char('patient_id', 26);
        $table->foreign(['organization_id', 'patient_id'])->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
    }

    public function up(): void
    {
        // Global reference catalogue (not tenant-owned). `system` leaves room for ICD-11.
        Schema::create('diagnosis_catalogue', function (Blueprint $table) {
            $table->id();
            $table->string('system', 10)->default('icd10');   // icd10|icd11
            $table->string('code', 20);
            $table->string('title', 500);
            $table->string('source', 40)->default('starter_sample'); // starter_sample|who_import|local
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['system', 'code']);
            $table->index('title');
        });

        Schema::create('encounters', function (Blueprint $table) {
            $this->base($table);
            $table->char('facility_id', 26);
            $table->char('department_id', 26)->nullable();
            $this->patientFk($table);
            $table->char('appointment_id', 26)->nullable();
            $table->char('attending_membership_id', 26)->nullable();
            $table->string('type', 20)->default('outpatient');   // outpatient|inpatient|emergency|telemedicine
            $table->string('status', 15)->default('open');       // open|completed|cancelled
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->text('chief_complaint')->nullable();         // encrypted
            $table->text('presenting_symptoms')->nullable();     // encrypted
            $table->string('disposition', 30)->nullable();       // discharged|admitted|referred|deceased|left_ama|follow_up
            $table->text('follow_up_instructions')->nullable();  // encrypted
            $table->string('cancel_reason', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'patient_id', 'started_at']);
            $table->index(['organization_id', 'facility_id', 'status']);
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('encounter_diagnoses', function (Blueprint $table) {
            $this->base($table);
            $table->char('encounter_id', 26);
            $this->patientFk($table);
            $table->unsignedBigInteger('catalogue_id')->nullable();
            $table->string('system', 10)->default('icd10');
            $table->string('code', 20)->nullable();
            $table->string('description', 500);
            $table->string('type', 15)->default('provisional'); // provisional|confirmed|differential
            $table->boolean('is_primary')->default(false);
            $table->string('status', 20)->default('active');    // active|ruled_out|resolved|entered_in_error
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'encounter_id']);
            $table->foreign(['organization_id', 'encounter_id'])->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
            $table->foreign('catalogue_id')->references('id')->on('diagnosis_catalogue')->nullOnDelete();
        });

        // ---- clinical notes: header + append-only versions + signatures + amendments ----
        Schema::create('clinical_notes', function (Blueprint $table) {
            $this->base($table);
            $table->char('encounter_id', 26);
            $this->patientFk($table);
            $table->string('type', 30);                          // soap|progress|examination|history|procedure|discharge_summary|nursing
            $table->unsignedBigInteger('author_user_id');
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'encounter_id']);
            $table->foreign(['organization_id', 'encounter_id'])->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
        });

        Schema::create('clinical_note_versions', function (Blueprint $table) {
            $this->base($table);
            $table->char('note_id', 26);
            $table->unsignedInteger('version_no');
            $table->text('content');                             // encrypted
            $table->string('kind', 15)->default('draft');        // draft|amendment
            $table->unsignedBigInteger('author_user_id');
            $table->char('prev_hash', 64);
            $table->char('content_hash', 64);                    // sha256(prev_hash | version | plaintext content)
            $table->timestamp('created_at')->useCurrent();
            // Two concurrent edits cannot both become version N: the second insert fails and the API answers 409.
            $table->unique(['note_id', 'version_no']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'note_id'])->references(['organization_id', 'id'])->on('clinical_notes')->restrictOnDelete();
        });

        Schema::create('clinical_note_signatures', function (Blueprint $table) {
            $this->base($table);
            $table->char('version_id', 26)->unique();            // a version is signed at most once
            $table->unsignedBigInteger('signed_by');
            $table->timestamp('signed_at');
            $table->char('content_hash', 64);
            $table->foreign(['organization_id', 'version_id'])->references(['organization_id', 'id'])->on('clinical_note_versions')->restrictOnDelete();
        });

        Schema::create('clinical_amendments', function (Blueprint $table) {
            $this->base($table);
            $table->char('note_id', 26);
            $table->char('amends_version_id', 26);               // the signed version being amended
            $table->char('new_version_id', 26);
            $table->string('reason', 500);
            $table->unsignedBigInteger('amended_by');
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['organization_id', 'note_id'])->references(['organization_id', 'id'])->on('clinical_notes')->restrictOnDelete();
        });

        Schema::create('vital_signs', function (Blueprint $table) {
            $this->base($table);
            $table->char('encounter_id', 26);
            $this->patientFk($table);
            $table->timestamp('recorded_at');
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->unsignedSmallInteger('pulse_bpm')->nullable();
            $table->unsignedSmallInteger('respiratory_rate')->nullable();
            $table->unsignedSmallInteger('systolic_mmhg')->nullable();
            $table->unsignedSmallInteger('diastolic_mmhg')->nullable();
            $table->unsignedTinyInteger('spo2_percent')->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('glucose_mmol_l', 4, 1)->nullable();
            $table->unsignedTinyInteger('pain_score')->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('entered_in_error')->default(false);
            $table->string('error_reason', 500)->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'patient_id', 'recorded_at']);
            $table->foreign(['organization_id', 'encounter_id'])->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
        });

        Schema::create('prescriptions', function (Blueprint $table) {
            $this->base($table);
            $table->char('encounter_id', 26);
            $this->patientFk($table);
            $table->unsignedBigInteger('prescriber_user_id');
            $table->string('status', 15)->default('issued');     // issued|cancelled|completed
            $table->text('allergy_override_reason')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'patient_id', 'status']);
            $table->foreign(['organization_id', 'encounter_id'])->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
        });

        Schema::create('prescription_items', function (Blueprint $table) {
            $this->base($table);
            $table->char('prescription_id', 26);
            $table->unsignedBigInteger('medication_id')->nullable();   // links to the pharmacy catalogue in Phase 5
            $table->string('medication_name');
            $table->string('dose', 100);
            $table->string('route', 30);
            $table->string('frequency', 100);
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->decimal('quantity', 8, 2)->nullable();
            $table->string('instructions', 500)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'prescription_id'])->references(['organization_id', 'id'])->on('prescriptions')->restrictOnDelete();
        });

        Schema::create('referrals', function (Blueprint $table) {
            $this->base($table);
            $table->char('encounter_id', 26);
            $this->patientFk($table);
            $table->char('to_facility_id', 26)->nullable();
            $table->string('to_name')->nullable();               // external provider, free text
            $table->string('specialty', 100)->nullable();
            $table->string('urgency', 15)->default('routine');   // routine|urgent|emergency
            $table->text('reason');                              // encrypted
            $table->string('status', 15)->default('issued');     // issued|accepted|completed|cancelled
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->foreign(['organization_id', 'encounter_id'])->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
        });

        // ---- nursing ----
        Schema::create('care_plans', function (Blueprint $table) {
            $this->base($table);
            $this->patientFk($table);
            $table->char('encounter_id', 26)->nullable();
            $table->string('title');
            $table->text('goals')->nullable();
            $table->string('status', 15)->default('active');     // active|completed|cancelled
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
        });

        Schema::create('care_plan_tasks', function (Blueprint $table) {
            $this->base($table);
            $table->char('care_plan_id', 26);
            $table->string('description', 500);
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->string('status', 15)->default('pending');    // pending|done|skipped
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status', 'due_at']);
            $table->foreign(['organization_id', 'care_plan_id'])->references(['organization_id', 'id'])->on('care_plans')->restrictOnDelete();
        });

        Schema::create('nursing_handovers', function (Blueprint $table) {
            $this->base($table);
            $table->char('encounter_id', 26);
            $this->patientFk($table);
            $table->unsignedBigInteger('from_user_id');
            $table->unsignedBigInteger('to_user_id')->nullable();
            $table->text('summary');                             // encrypted (situation, background, assessment, recommendation)
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['organization_id', 'encounter_id'])->references(['organization_id', 'id'])->on('encounters')->restrictOnDelete();
        });

        Schema::create('medication_administrations', function (Blueprint $table) {
            $this->base($table);
            $table->char('prescription_item_id', 26);
            $this->patientFk($table);
            $table->string('status', 10);                        // given|held|refused|missed
            $table->string('dose_given', 100)->nullable();
            $table->timestamp('administered_at');
            $table->unsignedBigInteger('administered_by');
            $table->unsignedBigInteger('witnessed_by')->nullable();
            $table->string('reason', 500)->nullable();
            $table->char('corrects_id', 26)->nullable();         // a correction is a NEW row pointing at the one it replaces
            $table->timestamp('created_at')->useCurrent();
            $table->index(['organization_id', 'patient_id', 'administered_at'], 'mar_org_patient_time_idx');
            $table->foreign(['organization_id', 'prescription_item_id'], 'mar_item_fk')->references(['organization_id', 'id'])->on('prescription_items')->restrictOnDelete();
        });

        foreach (['clinical_note_versions', 'clinical_note_signatures', 'clinical_amendments', 'medication_administrations', 'nursing_handovers'] as $t) {
            AppendOnly::protect($t);
        }
    }

    public function down(): void
    {
        foreach (['clinical_note_versions', 'clinical_note_signatures', 'clinical_amendments', 'medication_administrations', 'nursing_handovers'] as $t) {
            AppendOnly::unprotect($t);
        }
        foreach (['medication_administrations', 'nursing_handovers', 'care_plan_tasks', 'care_plans', 'referrals', 'prescription_items', 'prescriptions',
            'vital_signs', 'clinical_amendments', 'clinical_note_signatures', 'clinical_note_versions', 'clinical_notes', 'encounter_diagnoses',
            'encounters', 'diagnosis_catalogue'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
