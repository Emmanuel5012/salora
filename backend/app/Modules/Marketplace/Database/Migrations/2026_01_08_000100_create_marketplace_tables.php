<?php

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
        // The public face of a facility. Everything shown to the public is copied here ON PURPOSE: the public API never
        // reads the facilities table or any clinical table, so nothing internal can leak by adding a column elsewhere.
        Schema::create('marketplace_profiles', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->string('slug', 80)->unique();                        // global: it is the public address
            $t->string('display_name');
            $t->string('facility_type', 15);                         // hospital|clinic|pharmacy|laboratory|diagnostic|dental|other
            $t->string('summary', 300)->nullable();
            $t->text('description')->nullable();
            $t->string('state', 30);                                 // one of Nigeria's 36 states or FCT
            $t->string('lga', 80)->nullable();
            $t->string('city', 80);
            $t->string('address_line')->nullable();
            $t->decimal('latitude', 9, 6)->nullable();
            $t->decimal('longitude', 9, 6)->nullable();
            $t->string('phone', 20)->nullable();                     // public contact number
            $t->string('email')->nullable();
            $t->string('website')->nullable();
            $t->json('opening_hours')->nullable();                   // {"mon": "08:00-17:00", ...}
            $t->boolean('emergency_services')->default(false);
            $t->json('insurers_accepted')->nullable();               // names the facility chooses to advertise
            $t->string('status', 15)->default('draft');              // draft|pending_review|published|rejected|suspended
            $t->boolean('verified')->default(false);                 // set by the platform after checking licences
            $t->timestamp('verified_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamp('published_at')->nullable();
            $t->boolean('accepts_booking_requests')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'facility_id'], 'mp_facility_uq');
            $t->unique(['organization_id', 'id']);
            $t->index(['status', 'state'], 'mp_status_state_idx');
            $t->foreign(['organization_id', 'facility_id'], 'mp_facility_fk')->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('marketplace_services', function (Blueprint $t) {
            $this->base($t);
            $t->char('profile_id', 26);
            $t->string('name');
            $t->string('category', 20);                              // consultation|diagnostics|laboratory|imaging|pharmacy|dental|maternity|surgery|emergency|other
            $t->string('description', 500)->nullable();
            $t->unsignedBigInteger('price_from_minor')->nullable(); // "from" price in kobo; optional
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'profile_id'], 'mps_profile_idx');
            $t->foreign(['organization_id', 'profile_id'], 'mps_profile_fk')->references(['organization_id', 'id'])->on('marketplace_profiles')->cascadeOnDelete();
        });

        // Doctors listed BY THE FACILITY, only with the doctor's recorded consent.
        Schema::create('marketplace_providers', function (Blueprint $t) {
            $this->base($t);
            $t->char('profile_id', 26);
            $t->string('full_name');
            $t->string('title', 30)->nullable();                     // Dr, Prof, ...
            $t->string('specialty', 80);
            $t->text('bio')->nullable();
            $t->json('languages')->nullable();
            $t->unsignedTinyInteger('years_experience')->nullable();
            $t->string('licence_body', 30)->nullable();              // shown; the licence NUMBER is never published
            $t->boolean('consent_recorded');                         // the provider agreed to be listed
            $t->timestamp('consent_recorded_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'profile_id'], 'mpp_profile_idx');
            $t->foreign(['organization_id', 'profile_id'], 'mpp_profile_fk')->references(['organization_id', 'id'])->on('marketplace_profiles')->cascadeOnDelete();
        });

        // A request, not an appointment: the facility decides. Personal details are encrypted and expire.
        Schema::create('booking_requests', function (Blueprint $t) {
            $this->base($t);
            $t->char('profile_id', 26);
            $t->char('provider_id', 26)->nullable();
            $t->char('service_id', 26)->nullable();
            $t->string('reference', 16)->unique();                   // what the requester is given to track the request
            $t->text('requester_name');                              // encrypted
            $t->text('phone');                                       // encrypted
            $t->char('phone_hash', 64);                              // blind index: lookups and daily caps
            $t->text('note')->nullable();                            // encrypted; the form tells people not to put medical details here
            $t->date('preferred_date');
            $t->string('preferred_window', 10);                      // morning|afternoon|evening|any
            $t->string('status', 12)->default('new');                // new|confirmed|declined|cancelled|expired
            $t->timestamp('consent_at');
            $t->string('notice_version', 10);
            $t->timestamp('confirmed_for')->nullable();
            $t->string('decision_note', 300)->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('purged_at')->nullable();                  // personal details removed after the retention period
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'profile_id', 'status'], 'br_profile_status_idx');
            $t->index(['organization_id', 'phone_hash', 'created_at'], 'br_phone_idx');
            $t->foreign(['organization_id', 'profile_id'], 'br_profile_fk')->references(['organization_id', 'id'])->on('marketplace_profiles')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['booking_requests', 'marketplace_providers', 'marketplace_services', 'marketplace_profiles'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
