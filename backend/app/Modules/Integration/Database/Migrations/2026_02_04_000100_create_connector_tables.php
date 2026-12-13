<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hospital-side connector's own bookkeeping (documentation/DEPLOYMENT_ARCHITECTURE.md section 6). Created by every installation because
 * there is one codebase, but only a deployment that runs `connector:run` ever writes to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connector_state', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->text('value')->nullable();
        });

        // Event ids already handled: the hub delivers at least once, this makes handling once in effect.
        Schema::create('connector_processed_events', function (Blueprint $t) {
            $t->string('event_id', 40)->primary();
            $t->string('type', 60);
            $t->timestamp('processed_at');
        });

        // Booking requests waiting for the hospital's staff (or its scheduler). The payload holds the visitor's name and phone: encrypted.
        Schema::create('connector_booking_inbox', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->string('booking_id', 40)->unique();
            $t->string('reference', 16);
            $t->text('payload');
            $t->string('status', 12)->default('new');          // new | decided | cancelled | expired
            $t->timestamps();
        });

        // Decisions not yet delivered to the hub. Re-sent with the same idempotency key until the hub answers.
        Schema::create('connector_outbox', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->string('kind', 12);
            $t->string('booking_id', 40);
            $t->text('payload');
            $t->string('idempotency_key', 80);
            $t->string('status', 10)->default('pending');        // pending | sent | closed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('last_error', 60)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['connector_outbox', 'connector_booking_inbox', 'connector_processed_events', 'connector_state'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
