<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_devices', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->unsignedBigInteger('user_id');
            $t->string('name', 100);
            $t->string('platform', 10);                              // android|ios|other
            $t->json('facility_ids');                                // the facilities this device may hold data for
            $t->string('status', 10)->default('requested');          // requested|approved|revoked
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->unsignedBigInteger('revoked_by')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoke_reason', 300)->nullable();
            $t->unsignedBigInteger('token_id')->nullable();          // the Sanctum token bound to this device
            $t->timestamp('last_seen_at')->nullable();
            $t->integer('clock_offset_seconds')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'user_id'], 'sdev_user_idx');
            $t->index('token_id', 'sdev_token_idx');
        });

        // The change feed: ordered by the auto-increment id (the cursor). Written in the same transaction as the change.
        Schema::create('sync_changes', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26);
            $t->string('entity_type', 20);                           // patient|vital_sign|queue_entry|appointment
            $t->char('entity_id', 26);
            $t->string('op', 6)->default('upsert');                  // upsert|delete
            $t->text('payload');                                     // encrypted JSON snapshot, allow-listed fields only
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'facility_id', 'id'], 'schg_feed_idx');
        });

        // What each device sent, so a retried batch is answered, not re-applied.
        Schema::create('sync_mutations', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('device_id', 26);
            $t->char('client_mutation_id', 36);
            $t->string('type', 30);
            $t->string('status', 10);                                // applied|conflict|rejected
            $t->text('result');                                      // JSON: ids and codes only, no clinical content
            $t->text('payload')->nullable();                         // encrypted: what a REJECTED mutation carried, so nothing a nurse measured is lost
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['organization_id', 'device_id', 'client_mutation_id'], 'smut_unique');
        });

        Schema::create('sync_conflicts', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('device_id', 26);
            $t->unsignedBigInteger('mutation_id');
            $t->string('type', 30);
            $t->string('reason', 40);
            $t->text('client_payload');                              // encrypted: what the device sent
            $t->text('server_state')->nullable();                    // encrypted: what the server holds now
            $t->string('status', 10)->default('open');               // open|resolved
            $t->unsignedBigInteger('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('resolution_note', 500)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'status'], 'sconf_status_idx');
        });

        Schema::create('sync_state', function (Blueprint $t) {
            $t->char('organization_id', 26)->primary();
            $t->unsignedBigInteger('pruned_up_to')->default(0);      // changes at or below this id were deleted: older cursors must re-sync
        });

    }

    public function down(): void
    {
        foreach (['sync_state', 'sync_conflicts', 'sync_mutations', 'sync_changes', 'sync_devices'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
