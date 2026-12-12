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

    private function patientFk(Blueprint $table, string $name): void
    {
        $table->char('patient_id', 26);
        $table->foreign(['organization_id', 'patient_id'], $name)->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
    }

    public function up(): void
    {
        // ---------------------------------------------------------------- laboratory catalogue (per organization)
        Schema::create('lab_test_categories', function (Blueprint $table) {
            $this->base($table);
            $table->string('name');
            $table->timestamps();
            $table->unique(['organization_id', 'name']);
            $table->unique(['organization_id', 'id']);
        });

        Schema::create('lab_tests', function (Blueprint $table) {
            $this->base($table);
            $table->char('category_id', 26)->nullable();
            $table->string('code', 30);
            $table->string('name');
            $table->string('specimen_type', 40);                 // blood|serum|plasma|urine|stool|swab|csf|sputum|tissue|other
            $table->string('container', 60)->nullable();
            $table->text('collection_instructions')->nullable();
            $table->unsignedSmallInteger('turnaround_hours')->nullable();
            $table->unsignedBigInteger('price_minor')->nullable();  // reference price; billing (Phase 6) snapshots it
            $table->char('currency', 3)->default('NGN');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'id']);
        });

        Schema::create('lab_test_parameters', function (Blueprint $table) {
            $this->base($table);
            $table->char('test_id', 26);
            $table->string('code', 30);
            $table->string('name');
            $table->string('unit', 30)->nullable();
            $table->string('result_type', 10)->default('numeric'); // numeric|text|option
            $table->json('options')->nullable();                   // allowed values for result_type = option
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['test_id', 'code']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'test_id'])->references(['organization_id', 'id'])->on('lab_tests')->restrictOnDelete();
        });

        // Reference ranges are DEFINED BY THE LABORATORY (its validated methods and populations). The system never invents them.
        Schema::create('lab_reference_ranges', function (Blueprint $table) {
            $this->base($table);
            $table->char('parameter_id', 26);
            $table->string('sex', 10)->default('any');             // any|male|female
            $table->unsignedInteger('age_min_days')->default(0);
            $table->unsignedInteger('age_max_days')->default(43800); // ~120 years
            $table->decimal('low', 12, 4)->nullable();
            $table->decimal('high', 12, 4)->nullable();
            $table->decimal('critical_low', 12, 4)->nullable();
            $table->decimal('critical_high', 12, 4)->nullable();
            $table->string('text_range', 255)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'parameter_id'], 'lab_ranges_org_param_idx');
            $table->foreign(['organization_id', 'parameter_id'], 'lab_ranges_param_fk')->references(['organization_id', 'id'])->on('lab_test_parameters')->restrictOnDelete();
        });

        // ---------------------------------------------------------------- requests, samples, results
        Schema::create('lab_requests', function (Blueprint $table) {
            $this->base($table);
            $table->char('facility_id', 26);
            $this->patientFk($table, 'lab_req_patient_fk');
            $table->char('encounter_id', 26)->nullable();
            $table->unsignedBigInteger('ordered_by')->nullable();
            $table->string('external_requester')->nullable();      // walk-in / outside request when there is no encounter
            $table->string('priority', 10)->default('routine');    // routine|urgent|stat
            $table->string('status', 15)->default('ordered');      // ordered|collected|in_progress|completed|cancelled
            $table->text('clinical_notes')->nullable();            // encrypted
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'facility_id', 'status'], 'lab_req_facility_status_idx');
            $table->index(['organization_id', 'patient_id'], 'lab_req_patient_idx');
            $table->foreign(['organization_id', 'facility_id'], 'lab_req_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('lab_request_items', function (Blueprint $table) {
            $this->base($table);
            $table->char('request_id', 26);
            $table->char('test_id', 26);
            $table->string('test_name');                           // snapshot: catalogue edits never rewrite past requests
            $table->unsignedBigInteger('price_minor')->nullable();
            $table->string('status', 15)->default('pending');      // pending|resulted|verified|cancelled
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->unique(['request_id', 'test_id']);
            $table->foreign(['organization_id', 'request_id'], 'lab_item_req_fk')->references(['organization_id', 'id'])->on('lab_requests')->restrictOnDelete();
            $table->foreign(['organization_id', 'test_id'], 'lab_item_test_fk')->references(['organization_id', 'id'])->on('lab_tests')->restrictOnDelete();
        });

        Schema::create('lab_samples', function (Blueprint $table) {
            $this->base($table);
            $table->char('request_id', 26);
            $table->string('accession_number', 30);                // unique, human-readable sample id
            $table->string('specimen_type', 40);
            $table->string('status', 15)->default('collected');    // collected|received|rejected|processing|stored|disposed
            $table->timestamp('collected_at');
            $table->unsignedBigInteger('collected_by');
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'accession_number']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'request_id'], 'lab_sample_req_fk')->references(['organization_id', 'id'])->on('lab_requests')->restrictOnDelete();
        });

        // Chain of custody: every handling step is a new, immutable row.
        Schema::create('lab_sample_events', function (Blueprint $table) {
            $table->id();
            $table->char('organization_id', 26);
            $table->char('sample_id', 26);
            $table->string('event', 20);                           // collected|received|rejected|processing|stored|disposed
            $table->unsignedBigInteger('actor_user_id');
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['organization_id', 'sample_id'], 'lab_event_sample_fk')->references(['organization_id', 'id'])->on('lab_samples')->restrictOnDelete();
        });

        // Results are append-only: a correction is a new row that supersedes the old one.
        Schema::create('lab_results', function (Blueprint $table) {
            $this->base($table);
            $table->char('request_item_id', 26);
            $table->char('parameter_id', 26);
            $this->patientFk($table, 'lab_result_patient_fk');
            $table->text('value');                                 // encrypted
            $table->decimal('numeric_value', 14, 4)->nullable();
            $table->string('unit', 30)->nullable();
            $table->string('flag', 15)->default('normal');         // normal|low|high|critical_low|critical_high|abnormal|unflagged
            $table->string('reference_text', 255)->nullable();     // snapshot of the range used
            $table->char('supersedes_id', 26)->nullable();
            $table->string('correction_reason', 500)->nullable();
            $table->unsignedBigInteger('entered_by');
            $table->timestamp('entered_at')->useCurrent();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'request_item_id'], 'lab_result_item_idx');
            $table->foreign(['organization_id', 'request_item_id'], 'lab_result_item_fk')->references(['organization_id', 'id'])->on('lab_request_items')->restrictOnDelete();
            $table->foreign(['organization_id', 'parameter_id'], 'lab_result_param_fk')->references(['organization_id', 'id'])->on('lab_test_parameters')->restrictOnDelete();
        });

        Schema::create('lab_result_verifications', function (Blueprint $table) {
            $this->base($table);
            $table->char('request_item_id', 26);
            $table->string('outcome', 10);                         // approved|rejected
            $table->unsignedBigInteger('verified_by');
            $table->string('comment', 500)->nullable();
            $table->timestamp('verified_at')->useCurrent();
            $table->foreign(['organization_id', 'request_item_id'], 'lab_verif_item_fk')->references(['organization_id', 'id'])->on('lab_request_items')->restrictOnDelete();
        });

        Schema::create('critical_result_alerts', function (Blueprint $table) {
            $this->base($table);
            $table->char('facility_id', 26);
            $this->patientFk($table, 'crit_alert_patient_fk');
            $table->char('result_id', 26);
            $table->char('request_id', 26);
            $table->unsignedBigInteger('ordered_by')->nullable();
            $table->string('summary', 500);
            $table->string('status', 15)->default('open');         // open|acknowledged
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledgement_note', 500)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'facility_id', 'status'], 'crit_alert_facility_status_idx');
        });

        Schema::create('lab_quality_controls', function (Blueprint $table) {
            $this->base($table);
            $table->char('facility_id', 26);
            $table->char('parameter_id', 26);
            $table->string('level', 20);                           // low|normal|high
            $table->string('lot_number', 60)->nullable();
            $table->decimal('measured_value', 14, 4);
            $table->decimal('acceptable_low', 14, 4);
            $table->decimal('acceptable_high', 14, 4);
            $table->string('outcome', 5);                          // pass|fail
            $table->unsignedBigInteger('performed_by');
            $table->timestamp('performed_at')->useCurrent();
            $table->index(['organization_id', 'parameter_id', 'performed_at'], 'lab_qc_param_time_idx');
            $table->foreign(['organization_id', 'parameter_id'], 'lab_qc_param_fk')->references(['organization_id', 'id'])->on('lab_test_parameters')->restrictOnDelete();
        });

        foreach (['lab_sample_events', 'lab_results', 'lab_result_verifications', 'lab_quality_controls'] as $t) {
            AppendOnly::protect($t);
        }
    }

    public function down(): void
    {
        foreach (['lab_sample_events', 'lab_results', 'lab_result_verifications', 'lab_quality_controls'] as $t) {
            AppendOnly::unprotect($t);
        }
        foreach (['lab_quality_controls', 'critical_result_alerts', 'lab_result_verifications', 'lab_results', 'lab_sample_events', 'lab_samples',
            'lab_request_items', 'lab_requests', 'lab_reference_ranges', 'lab_test_parameters', 'lab_tests', 'lab_test_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
