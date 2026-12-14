<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // In-app notifications for staff. The text is generic and never carries clinical detail; it points at the record.
        Schema::create('user_notifications', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->unsignedBigInteger('user_id');
            $t->char('facility_id', 26)->nullable();
            $t->string('kind', 40);
            $t->string('title', 200);
            $t->string('body', 500)->nullable();
            $t->string('entity_type', 40)->nullable();
            $t->string('entity_id', 26)->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'user_id', 'read_at'], 'notif_user_read_ix');
        });

        // Email and SMS leave through an outbox: written in the same transaction as the thing that caused them, sent by a worker, retried on failure.
        Schema::create('outbound_messages', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->string('channel', 5);                                 // email|sms
            $t->text('recipient');                                    // encrypted
            $t->string('subject', 200)->nullable();
            $t->text('body');                                         // encrypted
            $t->string('purpose', 14);                                // transactional|marketing|staff
            $t->string('kind', 40);
            $t->char('patient_id', 26)->nullable();
            $t->string('entity_type', 40)->nullable();
            $t->string('entity_id', 26)->nullable();
            $t->string('dedupe_key', 120)->nullable();
            $t->string('status', 10)->default('queued');              // queued|sent|logged|failed|skipped|cancelled
            $t->string('skip_reason', 120)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('last_error', 300)->nullable();
            $t->string('provider', 20)->nullable();
            $t->string('provider_ref', 100)->nullable();
            $t->timestamp('send_after')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status', 'send_after'], 'outbox_due_ix');
            $t->unique(['organization_id', 'dedupe_key'], 'outbox_dedupe_uq');
        });

        Schema::create('staff_messages', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('thread_id', 26);
            $t->unsignedBigInteger('from_user_id');
            $t->unsignedBigInteger('to_user_id');
            $t->string('subject', 200);
            $t->text('body');                                         // encrypted
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'to_user_id', 'read_at'], 'staffmsg_inbox_ix');
            $t->index(['organization_id', 'thread_id', 'created_at'], 'staffmsg_thread_ix');
        });
    }

    public function down(): void
    {
        foreach (['staff_messages', 'outbound_messages', 'user_notifications'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
