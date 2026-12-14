<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a hospital reports about a booking after the decision: the payment status it records on its side (the marketplace takes no payments and holds no card or bank
 * details) and requests to notify the visitor. Both are append-only logs; the visitor's status page shows the latest of each.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_booking_payments', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('request_id', 26);
            $t->char('connection_id', 26);
            $t->string('status', 10);                    // pending | paid | failed | refunded
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3)->default('NGN');
            $t->string('reference', 64)->nullable();
            $t->timestamp('reported_at');
            $t->index(['request_id', 'reported_at'], 'pbp_request_idx');
            $t->foreign('request_id')->references('id')->on('provider_booking_requests')->cascadeOnDelete();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->restrictOnDelete();
        });

        Schema::create('provider_booking_notices', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('request_id', 26);
            $t->char('connection_id', 26);
            $t->string('template', 30);                  // booking_confirmed | booking_rejected | booking_reminder | booking_changed
            $t->json('variables')->nullable();           // whitelisted: when, facility_phone
            $t->string('message', 300);                  // the fixed text for the template, built here; free text from the hospital is never shown
            $t->string('delivery', 12)->default('shown');// shown on the status page; 'sent' only once a provider exists
            $t->char('content_hash', 64);
            $t->timestamp('created_at');
            $t->unique(['request_id', 'content_hash'], 'pbn_dedupe_uq');
            $t->foreign('request_id')->references('id')->on('provider_booking_requests')->cascadeOnDelete();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_booking_notices');
        Schema::dropIfExists('provider_booking_payments');
    }
};
