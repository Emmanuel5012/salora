<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an externally hosted provider chose to publish (documentation/DEPLOYMENT_ARCHITECTURE.md section 9). Only allow-listed public fields live
 * here; a provider that runs in the shared cloud still publishes through marketplace_* until the public API is switched over. Not tenant-scoped:
 * rows are reached through their connection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_public_profiles', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('connection_id', 26);
            $t->char('organization_id', 26);
            $t->string('external_id', 64);
            $t->string('parent_external_id', 64)->nullable();
            $t->string('public_slug', 80)->unique();
            $t->string('display_name');
            $t->string('facility_type', 15);
            $t->string('summary', 300)->nullable();
            $t->text('description')->nullable();
            $t->string('state', 30);
            $t->string('lga', 80)->nullable();
            $t->string('city', 80);
            $t->string('address_line')->nullable();
            $t->decimal('latitude', 9, 6)->nullable();
            $t->decimal('longitude', 9, 6)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email')->nullable();
            $t->string('website')->nullable();
            $t->json('opening_hours')->nullable();
            $t->boolean('emergency_services')->default(false);
            $t->json('insurers_accepted')->nullable();
            $t->boolean('accepts_booking_requests')->default(true);
            $t->unsignedSmallInteger('booking_response_window_hours')->nullable();
            $t->string('status', 15)->default('pending_review');   // pending_review | published | rejected | suspended | withdrawn (draft is not used: a push is a submission)
            $t->boolean('verified')->default(false);
            $t->timestamp('verified_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->unsignedBigInteger('version');
            $t->timestamp('published_at')->nullable();
            $t->timestamp('source_updated_at')->nullable();
            $t->timestamps();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $t->unique(['connection_id', 'external_id'], 'ppp_external_unique');
            $t->index(['status', 'state'], 'ppp_status_state_idx');
        });

        Schema::create('provider_service_publications', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('profile_id', 26);
            $t->char('connection_id', 26);
            $t->string('kind', 12);                                // service | lab_test | diagnostic | pharmacy | department | doctor | insurer
            $t->string('external_id', 64);
            $t->string('name');
            $t->string('category', 20)->nullable();
            $t->string('description', 500)->nullable();
            $t->unsignedBigInteger('price_from_minor')->nullable();
            $t->json('details')->nullable();                       // validated per kind: preparation, turnaround, a doctor's allow-listed fields, hours
            $t->json('availability_hint')->nullable();             // {as_of, granularity, days: [...]}: a hint, never a confirmation
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('version');
            $t->timestamps();
            $t->foreign('profile_id')->references('id')->on('provider_public_profiles')->cascadeOnDelete();
            $t->foreign('connection_id')->references('id')->on('integration_connections')->cascadeOnDelete();
            $t->unique(['profile_id', 'kind', 'external_id'], 'psp_external_unique');
            $t->index(['kind', 'category'], 'psp_kind_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_service_publications');
        Schema::dropIfExists('provider_public_profiles');
    }
};
