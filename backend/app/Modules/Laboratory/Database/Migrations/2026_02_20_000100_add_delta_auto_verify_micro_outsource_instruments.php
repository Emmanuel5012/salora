<?php

use App\Support\Database\AppendOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function base(Blueprint $t): void
    {
        $t->char('id', 26)->primary();
        $t->char('organization_id', 26);
    }

    public function up(): void
    {
        Schema::table('lab_test_parameters', fn (Blueprint $t) => $t->decimal('delta_percent', 5, 1)->nullable());   // a change bigger than this against the patient's last verified value is flagged

        Schema::table('lab_tests', function (Blueprint $t) {
            $t->string('kind', 12)->default('standard');             // standard|microbiology
            $t->boolean('auto_verify')->default(false);              // opt-in, and only if the organization switched auto-verification on
        });

        Schema::table('lab_results', function (Blueprint $t) {
            $t->boolean('delta_flag')->default(false);
            $t->decimal('delta_previous', 14, 4)->nullable();
            $t->decimal('delta_change_percent', 8, 1)->nullable();
        });

        Schema::table('lab_result_verifications', function (Blueprint $t) {
            $t->boolean('auto')->default(false);                     // verified by rule, with no second person
            $t->boolean('delta_reviewed')->default(false);
        });

        // Culture and sensitivity: a report per version, its isolates, and each isolate's susceptibilities. All append-only; the latest report is the current one.
        Schema::create('micro_reports', function (Blueprint $t) {
            $this->base($t);
            $t->char('request_item_id', 26);
            $t->unsignedSmallInteger('version');
            $t->string('growth', 14);                                // no_growth|growth|contaminated
            $t->text('gram_stain')->nullable();                      // encrypted
            $t->text('comment')->nullable();                         // encrypted
            $t->unsignedBigInteger('entered_by');
            $t->timestamp('entered_at');
            $t->char('supersedes_id', 26)->nullable();
            $t->string('correction_reason', 500)->nullable();
            $t->unique(['organization_id', 'id']);
            $t->unique(['request_item_id', 'version'], 'micro_version_uq');
            $t->unique('supersedes_id', 'micro_supersede_once_uq');
            $t->foreign(['organization_id', 'request_item_id'], 'micro_item_fk')->references(['organization_id', 'id'])->on('lab_request_items')->restrictOnDelete();
        });

        Schema::create('micro_isolates', function (Blueprint $t) {
            $this->base($t);
            $t->char('report_id', 26);
            $t->string('organism', 150);
            $t->string('colony_count', 40)->nullable();
            $t->unsignedTinyInteger('position')->default(0);
            $t->unique(['organization_id', 'id']);
            $t->foreign(['organization_id', 'report_id'], 'isolate_report_fk')->references(['organization_id', 'id'])->on('micro_reports')->restrictOnDelete();
        });

        Schema::create('micro_susceptibilities', function (Blueprint $t) {
            $this->base($t);
            $t->char('isolate_id', 26);
            $t->string('antibiotic', 100);
            $t->char('interpretation', 1);                           // S|I|R
            $t->string('mic', 20)->nullable();
            $t->unsignedSmallInteger('zone_mm')->nullable();
            $t->foreign(['organization_id', 'isolate_id'], 'suscept_isolate_fk')->references(['organization_id', 'id'])->on('micro_isolates')->restrictOnDelete();
        });
        foreach (['micro_reports', 'micro_isolates', 'micro_susceptibilities'] as $table) {
            AppendOnly::protect($table);
        }

        Schema::create('lab_outsourced', function (Blueprint $t) {
            $this->base($t);
            $t->char('request_item_id', 26);
            $t->char('facility_id', 26);
            $t->string('lab_name');
            $t->string('tracking_ref', 100)->nullable();
            $t->timestamp('sent_at');
            $t->unsignedBigInteger('sent_by');
            $t->date('expected_back_on')->nullable();
            $t->string('status', 10)->default('sent');              // sent|received|cancelled
            $t->timestamp('received_at')->nullable();
            $t->unsignedBigInteger('received_by')->nullable();
            $t->string('note', 300)->nullable();
            $t->char('open_key', 26)->nullable();                   // = request_item_id while sent: one open send-out per test
            $t->timestamps();
            $t->unique('open_key', 'outsourced_one_open_uq');
            $t->index(['organization_id', 'facility_id', 'status'], 'outsourced_status_ix');
            $t->foreign(['organization_id', 'request_item_id'], 'outsourced_item_fk')->references(['organization_id', 'id'])->on('lab_request_items')->restrictOnDelete();
        });

        Schema::create('lab_instruments', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->string('code', 40);
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'code'], 'instrument_code_uq');
            $t->unique(['organization_id', 'id']);
        });

        // What an analyser (or its middleware) reported, held until a scientist accepts it. Nothing here is a patient result yet.
        Schema::create('lab_instrument_results', function (Blueprint $t) {
            $this->base($t);
            $t->char('instrument_id', 26);
            $t->string('accession_number', 30);
            $t->string('parameter_code', 30);
            $t->text('value');                                       // encrypted
            $t->string('unit', 30)->nullable();
            $t->timestamp('measured_at');
            $t->string('status', 10)->default('pending');            // pending|accepted|rejected|unmatched
            $t->char('request_item_id', 26)->nullable();
            $t->char('parameter_id', 26)->nullable();
            $t->unsignedBigInteger('received_by');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('reject_reason', 300)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'instrument_id', 'accession_number', 'parameter_code', 'measured_at'], 'instrument_result_once_uq');
            $t->index(['organization_id', 'status'], 'instrument_status_ix');
            $t->foreign(['organization_id', 'instrument_id'], 'instrument_result_fk')->references(['organization_id', 'id'])->on('lab_instruments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['micro_susceptibilities', 'micro_isolates', 'micro_reports'] as $t) {
            AppendOnly::unprotect($t);
        }
        foreach (['lab_instrument_results', 'lab_instruments', 'lab_outsourced', 'micro_susceptibilities', 'micro_isolates', 'micro_reports'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('lab_result_verifications', fn (Blueprint $t) => $t->dropColumn(['auto', 'delta_reviewed']));
        Schema::table('lab_results', fn (Blueprint $t) => $t->dropColumn(['delta_flag', 'delta_previous', 'delta_change_percent']));
        Schema::table('lab_tests', fn (Blueprint $t) => $t->dropColumn(['kind', 'auto_verify']));
        Schema::table('lab_test_parameters', fn (Blueprint $t) => $t->dropColumn('delta_percent'));
    }
};
