<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('chain_key', 26);              // organization id, or 'platform'
            $table->unsignedBigInteger('chain_seq');
            $table->char('organization_id', 26)->nullable()->index();
            $table->char('facility_id', 26)->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->string('actor_type', 20);
            $table->string('action', 191)->index();
            $table->string('entity_type', 191)->nullable();
            $table->string('entity_id', 64)->nullable();
            $table->text('justification')->nullable();
            // TEXT (not JSON) on purpose: the exact bytes are covered by the hash.
            $table->longText('changes');
            $table->string('request_id', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 250)->nullable();
            $table->dateTime('occurred_at', 6)->index();
            $table->char('prev_hash', 64);
            $table->char('hash', 64);

            $table->unique(['chain_key', 'chain_seq']);   // prevents forked chains
            $table->index(['organization_id', 'entity_type', 'entity_id']);
        });

        // Defence in depth: the database itself rejects rewriting history.
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'audit_logs is append-only\'');
            DB::unprepared('CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'audit_logs is append-only\'');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_delete');
        }
        Schema::dropIfExists('audit_logs');
    }
};
