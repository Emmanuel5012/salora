<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_requests', function (Blueprint $t) {
            $t->string('request_number', 30)->nullable();            // null on requests made before numbers existed
            $t->text('duplicate_override_reason')->nullable();       // encrypted; why a test already on order was ordered again
            $t->unique(['organization_id', 'request_number'], 'lab_req_number_uq');
        });

        Schema::table('lab_request_items', function (Blueprint $t) {
            $t->string('cancel_reason', 500)->nullable();
            $t->timestamp('due_at')->nullable();                     // order time + the test's turnaround; null when the test has none
        });

        Schema::table('lab_results', function (Blueprint $t) {
            $t->text('comment')->nullable();                         // encrypted; the bench scientist's remark on this value
        });

        // Order sets: a named group of tests ordered together. Ordering expands it to its tests; the request records the tests, not the panel.
        Schema::create('lab_panels', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->string('code', 30);
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('lab_panel_tests', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('panel_id', 26);
            $t->char('test_id', 26);
            $t->unique(['panel_id', 'test_id']);
            $t->foreign(['organization_id', 'panel_id'], 'lab_panel_tests_panel_fk')->references(['organization_id', 'id'])->on('lab_panels')->cascadeOnDelete();
            $t->foreign(['organization_id', 'test_id'], 'lab_panel_tests_test_fk')->references(['organization_id', 'id'])->on('lab_tests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_panel_tests');
        Schema::dropIfExists('lab_panels');
        Schema::table('lab_results', fn (Blueprint $t) => $t->dropColumn('comment'));
        Schema::table('lab_request_items', fn (Blueprint $t) => $t->dropColumn(['cancel_reason', 'due_at']));
        Schema::table('lab_requests', function (Blueprint $t) {
            $t->dropUnique('lab_req_number_uq');
            $t->dropColumn(['request_number', 'duplicate_override_reason']);
        });
    }
};
