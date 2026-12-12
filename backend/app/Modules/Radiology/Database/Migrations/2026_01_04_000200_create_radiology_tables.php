<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imaging_services', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->string('code', 30);
            $table->string('name');
            $table->string('modality', 15);                        // xray|ultrasound|ct|mri|ecg|mammography|fluoroscopy|other
            $table->string('body_part', 60)->nullable();
            $table->text('preparation_instructions')->nullable();
            $table->unsignedBigInteger('price_minor')->nullable();
            $table->char('currency', 3)->default('NGN');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'id']);
        });

        Schema::create('imaging_requests', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->char('patient_id', 26);
            $table->char('encounter_id', 26)->nullable();
            $table->char('service_id', 26);
            $table->string('service_name');                        // snapshot
            $table->unsignedBigInteger('price_minor')->nullable();
            $table->unsignedBigInteger('ordered_by')->nullable();
            $table->string('external_requester')->nullable();
            $table->string('priority', 10)->default('routine');    // routine|urgent|stat
            $table->string('status', 15)->default('ordered');      // ordered|scheduled|in_progress|performed|reported|cancelled
            $table->text('clinical_indication');                   // encrypted; required, a radiologist needs the question
            $table->boolean('pregnancy_checked')->default(false);  // safety acknowledgement for ionising modalities
            $table->timestamp('scheduled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'facility_id', 'status'], 'img_req_facility_status_idx');
            $table->index(['organization_id', 'patient_id'], 'img_req_patient_idx');
            $table->foreign(['organization_id', 'facility_id'], 'img_req_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $table->foreign(['organization_id', 'patient_id'], 'img_req_patient_fk')->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
            $table->foreign(['organization_id', 'service_id'], 'img_req_service_fk')->references(['organization_id', 'id'])->on('imaging_services')->restrictOnDelete();
        });

        Schema::create('imaging_studies', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('request_id', 26)->unique();
            $table->unsignedBigInteger('performed_by');
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->string('dicom_study_uid', 128)->nullable();    // PACS/DICOM integration readiness
            $table->string('technique_notes', 1000)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'request_id'], 'img_study_req_fk')->references(['organization_id', 'id'])->on('imaging_requests')->restrictOnDelete();
        });

        Schema::create('imaging_files', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('study_id', 26);
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('storage_path');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
            $table->foreign(['organization_id', 'study_id'], 'img_file_study_fk')->references(['organization_id', 'id'])->on('imaging_studies')->restrictOnDelete();
        });

        Schema::create('imaging_reports', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('study_id', 26)->unique();
            $table->unsignedBigInteger('radiologist_user_id');
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'study_id'], 'img_report_study_fk')->references(['organization_id', 'id'])->on('imaging_studies')->restrictOnDelete();
        });

        // Same discipline as clinical notes: append-only versions, signed once, corrected only by amendment.
        Schema::create('imaging_report_versions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('report_id', 26);
            $table->unsignedInteger('version_no');
            $table->text('findings');                              // encrypted
            $table->text('impression');                            // encrypted
            $table->string('kind', 10)->default('draft');          // draft|amendment
            $table->string('amendment_reason', 500)->nullable();
            $table->unsignedBigInteger('author_user_id');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['report_id', 'version_no']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'report_id'], 'img_ver_report_fk')->references(['organization_id', 'id'])->on('imaging_reports')->restrictOnDelete();
        });

        Schema::create('imaging_report_signatures', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('version_id', 26)->unique();
            $table->unsignedBigInteger('signed_by');
            $table->timestamp('signed_at');
            $table->foreign(['organization_id', 'version_id'], 'img_sig_version_fk')->references(['organization_id', 'id'])->on('imaging_report_versions')->restrictOnDelete();
        });

        foreach (['imaging_report_versions', 'imaging_report_signatures'] as $t) {
            AppendOnly::protect($t);
        }
    }

    public function down(): void
    {
        foreach (['imaging_report_versions', 'imaging_report_signatures'] as $t) {
            AppendOnly::unprotect($t);
        }
        foreach (['imaging_report_signatures', 'imaging_report_versions', 'imaging_reports', 'imaging_files', 'imaging_studies', 'imaging_requests', 'imaging_services'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
