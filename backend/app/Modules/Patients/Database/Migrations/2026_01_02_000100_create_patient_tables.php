<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Every child row must belong to a patient of the SAME organization (composite FK). */
    private function patientChild(Blueprint $table): void
    {
        $table->char('id', 26)->primary();
        $table->char('organization_id', 26);
        $table->char('patient_id', 26);
        $table->foreign(['organization_id', 'patient_id'])->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->char('organization_id', 26);
            $table->string('name', 60);
            $table->unsignedBigInteger('value')->default(0);
            $table->primary(['organization_id', 'name']);
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('patients', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('registered_facility_id', 26);
            $table->string('mrn', 30);
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100);
            $table->string('search_name');                       // lower(last first middle) for prefix search
            $table->date('date_of_birth');
            $table->string('sex', 10);                           // male|female|other|unknown
            $table->string('marital_status', 20)->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->char('phone_hash', 64)->nullable();          // blind index of the primary phone
            $table->string('status', 20)->default('active');     // active|inactive|deceased|merged
            $table->char('merged_into_id', 26)->nullable();
            $table->timestamp('deceased_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'mrn']);
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'search_name']);
            $table->index(['organization_id', 'phone_hash']);
            $table->index(['organization_id', 'date_of_birth']);
            $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
            $table->foreign(['organization_id', 'registered_facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('patient_identifiers', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('type', 30);                          // national_id|passport|nhis|drivers_licence|other
            $table->text('value');                               // encrypted
            $table->char('value_hash', 64);                      // blind index for exact lookup / duplicates
            $table->string('issuer', 100)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'type', 'value_hash']);
        });

        Schema::create('patient_contacts', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('kind', 20);                          // self|next_of_kin|emergency
            $table->string('name')->nullable();
            $table->string('relationship', 50)->nullable();
            $table->string('phone', 30)->nullable();
            $table->char('phone_hash', 64)->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->index(['organization_id', 'phone_hash']);
        });

        Schema::create('patient_addresses', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('type', 20)->default('home');
            $table->string('line')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('lga', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->char('country_code', 2)->default('NG');
            $table->boolean('is_primary')->default(true);
            $table->timestamps();
        });

        Schema::create('patient_guardians', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('guardian_name');
            $table->string('relationship', 50);
            $table->string('phone', 30)->nullable();
            $table->char('guardian_patient_id', 26)->nullable();
            $table->boolean('is_legal_guardian')->default(false);
            $table->timestamps();
        });

        Schema::create('patient_consents', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('type', 40);                          // treatment|data_sharing|research|marketing|cross_facility_access
            $table->boolean('granted');
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('patient_allergies', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('allergen');
            $table->string('reaction')->nullable();
            $table->string('severity', 20)->default('moderate'); // mild|moderate|severe|life_threatening
            $table->string('status', 20)->default('active');     // active|resolved
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_conditions', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('name');
            $table->string('icd10_code', 10)->nullable();
            $table->string('status', 20)->default('active');     // active|chronic|resolved
            $table->date('onset_date')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_alerts', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('type', 20);                          // clinical|safety|administrative
            $table->string('severity', 20)->default('info');     // info|warning|critical
            $table->string('message', 500);
            $table->boolean('is_active')->default(true);
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_documents', function (Blueprint $table) {
            $this->patientChild($table);
            $table->string('category', 40)->default('other');    // referral|lab_report|imaging|consent_form|id|other
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('storage_path');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_merge_history', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('source_patient_id', 26);
            $table->char('target_patient_id', 26);
            $table->unsignedBigInteger('merged_by');
            $table->string('reason', 500);
            $table->longText('moved');                           // JSON {table: [row ids]} - enough to reverse the merge
            $table->timestamp('merged_at');
            $table->foreign(['organization_id', 'source_patient_id'], 'pmh_source_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
            $table->foreign(['organization_id', 'target_patient_id'], 'pmh_target_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['patient_merge_history', 'patient_documents', 'patient_alerts', 'patient_conditions', 'patient_allergies', 'patient_consents',
            'patient_guardians', 'patient_addresses', 'patient_contacts', 'patient_identifiers', 'patients', 'document_sequences'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
