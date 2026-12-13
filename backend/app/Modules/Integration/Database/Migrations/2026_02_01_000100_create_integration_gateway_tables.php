<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The integration gateway (documentation/DEPLOYMENT_ARCHITECTURE.md sections 7 and 9). These tables are deliberately NOT tenant-scoped: a
 * request arrives with a connection's token, not a user session, so every query filters by connection_id (and a test proves one connection
 * cannot reach another's rows). Additions to the design's table list: integration_idempotency_keys, and client_id / last_sequence / queue_depth
 * columns on the connection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_connections', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('environment_id', 26)->nullable();
            $t->string('client_id', 40)->unique();
            $t->string('transport', 20);                       // in_process | pull_connector | push_webhook
            $t->string('status', 20)->default('active');       // pending | active | degraded | offline | suspended | revoked
            $t->json('scopes');
            $t->boolean('mtls_required')->default(false);
            $t->string('client_cert_fingerprint', 64)->nullable();
            $t->unsignedBigInteger('last_sequence')->default(0);
            $t->timestamp('last_heartbeat_at')->nullable();
            $t->timestamp('last_success_at')->nullable();
            $t->string('software_version', 40)->nullable();
            $t->unsignedInteger('queue_depth')->nullable();
            $t->string('suspended_reason', 300)->nullable();
            $t->timestamps();
            $t->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $t->foreign('environment_id')->references('id')->on('deployment_environments')->nullOnDelete();
            $t->unique(['organization_id', 'transport', 'environment_id'], 'ic_org_transport_env_unique');
            $t->index('status');
        });

        Schema::create('integration_credentials', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->string('kind', 20);                            // client_secret | public_key | webhook_secret
            $t->string('key_id', 40)->unique();
            $t->string('secret_hash', 64)->nullable();         // sha256 of a high-entropy random secret
            $t->text('secret_encrypted')->nullable();          // webhook secrets (the hub must sign with them) and public keys
            $t->string('status', 10)->default('active');       // active | next | retired
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('rotated_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->index(['connection_id', 'kind', 'status']);
        });

        Schema::create('integration_events', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->string('direction', 8);                        // outbound (hub to hospital) | inbound
            $t->string('event_id', 40);
            $t->unsignedBigInteger('sequence')->nullable();    // outbound only: per-connection cursor
            $t->string('type', 60);
            $t->unsignedSmallInteger('schema_version')->default(1);
            $t->string('aggregate_type', 40)->nullable();
            $t->string('aggregate_id', 64)->nullable();
            $t->text('payload');                               // encrypted json
            $t->string('status', 14)->default('pending');      // pending | delivered | acknowledged | failed | dead | expired
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamp('expires_at')->nullable();          // after this an undelivered event is dead-lettered; a manual retry restarts it
            $t->string('last_error', 60)->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->timestamp('occurred_at');
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->unique(['connection_id', 'direction', 'event_id'], 'ie_event_unique');
            $t->unique(['connection_id', 'sequence'], 'ie_sequence_unique');
            $t->index(['connection_id', 'direction', 'status', 'next_attempt_at'], 'ie_dispatch_idx');
        });

        Schema::create('integration_webhooks', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26)->unique();
            $t->string('url', 500);
            $t->json('event_types')->nullable();               // null: every type
            $t->string('status', 10)->default('active');
            $t->timestamp('last_delivery_at')->nullable();
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
        });

        Schema::create('integration_delivery_logs', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->char('event_row_id', 26);
            $t->unsignedSmallInteger('attempt');
            $t->string('transport', 20);
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('error_class', 60)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->foreign('event_row_id')->references('id')->on('integration_events')->cascadeOnDelete();
            $t->index(['connection_id', 'created_at']);
        });

        Schema::create('integration_sync_checkpoints', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->string('stream', 20);
            $t->unsignedBigInteger('last_acked_sequence')->default(0);
            $t->timestamp('last_success_at')->nullable();
            $t->timestamp('last_full_sync_at')->nullable();
            $t->string('state_hash', 64)->nullable();
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->unique(['connection_id', 'stream']);
        });

        Schema::create('integration_conflicts', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->char('event_row_id', 26)->nullable();
            $t->string('kind', 24);                            // availability_changed | version_mismatch | duplicate_booking | dead_letter | identity_mismatch
            $t->string('local_summary', 300)->nullable();
            $t->string('remote_summary', 300)->nullable();
            $t->string('status', 10)->default('open');         // open | resolved
            $t->char('resolved_by', 26)->nullable();
            $t->string('resolution_note', 300)->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->foreign('event_row_id')->references('id')->on('integration_events')->nullOnDelete();
            $t->index(['connection_id', 'status']);
        });

        Schema::create('integration_idempotency_keys', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->string('idempotency_key', 80);
            $t->string('method', 8);
            $t->string('path', 200);
            $t->string('request_hash', 64);
            $t->unsignedSmallInteger('response_status');
            $t->text('response_body');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->unique(['connection_id', 'idempotency_key'], 'iik_unique');
        });
    }

    public function down(): void
    {
        foreach (['integration_idempotency_keys', 'integration_conflicts', 'integration_sync_checkpoints', 'integration_delivery_logs', 'integration_webhooks', 'integration_events', 'integration_credentials', 'integration_connections'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
