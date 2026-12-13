<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online requests to providers hosted elsewhere. Kept apart from `booking_requests`, which is bound by composite foreign keys to local
 * marketplace listings of one organization; the shape is the same on purpose (encrypted personal details, blind index, reference, expiry).
 * `booking_request_history` records every status change for BOTH kinds (request_kind: marketplace | provider) and is append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_booking_requests', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->char('profile_id', 26);
            $t->char('service_item_id', 26)->nullable();
            $t->char('doctor_item_id', 26)->nullable();
            $t->string('reference', 16)->unique();
            $t->text('requester_name');                              // encrypted
            $t->text('phone');                                       // encrypted
            $t->char('phone_hash', 64);                              // blind index for lookups and daily caps
            $t->text('note')->nullable();                            // encrypted
            $t->date('preferred_date');
            $t->string('preferred_window', 10);
            $t->string('status', 12)->default('new');                // new | proposed | confirmed | declined | cancelled | expired | completed | no_show
            $t->timestamp('consent_at');
            $t->string('notice_version', 10);
            $t->timestamp('expires_at');
            $t->timestamp('confirmed_for')->nullable();
            $t->timestamp('proposed_for')->nullable();
            $t->string('hospital_reference', 64)->nullable();
            $t->string('reason_code', 40)->nullable();
            $t->string('public_message', 300)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('purged_at')->nullable();
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->restrictOnDelete();
            $t->foreign('profile_id')->references('id')->on('provider_public_profiles')->restrictOnDelete();
            $t->index(['profile_id', 'created_at'], 'pbr_profile_idx');
            $t->index(['profile_id', 'phone_hash', 'created_at'], 'pbr_phone_idx');
            $t->index(['status', 'expires_at'], 'pbr_expiry_idx');
        });

        Schema::create('booking_request_history', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->string('request_kind', 12);                          // marketplace | provider
            $t->char('request_id', 26);
            $t->string('status', 12);
            $t->string('source', 10);                                // hub | hospital | visitor | system
            $t->string('reason_code', 40)->nullable();
            $t->string('public_message', 300)->nullable();           // what the visitor may read
            $t->string('event_id', 40)->nullable();
            $t->timestamp('occurred_at');
            $t->index(['request_kind', 'request_id', 'occurred_at'], 'brh_request_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_request_history');
        Schema::dropIfExists('provider_booking_requests');
    }
};
