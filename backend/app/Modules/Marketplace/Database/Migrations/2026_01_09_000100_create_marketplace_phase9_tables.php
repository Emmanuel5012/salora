<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_services', function (Blueprint $t) {
            $t->string('prep_instructions', 300)->nullable();        // e.g. "Fast for 8 hours"; shown for tests and scans
            $t->unsignedSmallInteger('turnaround_hours')->nullable();
        });

        // A medicine a pharmacy CHOOSES to show. The public sees only a coarse status that a scheduled job copies from stock:
        // the public API never reads inventory tables, and never sees quantities, batches or prices.
        Schema::create('marketplace_medicines', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('profile_id', 26);
            $t->char('medication_id', 26);
            $t->string('public_name');                               // generic name + strength, copied when listed
            $t->boolean('requires_prescription');
            $t->string('status', 10)->default('unknown');            // in_stock|low|out|unknown
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'profile_id', 'medication_id'], 'mpm_unique');
            $t->index(['status', 'public_name'], 'mpm_status_name_idx');
            $t->foreign(['organization_id', 'profile_id'], 'mpm_profile_fk')->references(['organization_id', 'id'])->on('marketplace_profiles')->cascadeOnDelete();
            $t->foreign(['organization_id', 'medication_id'], 'mpm_medication_fk')->references(['organization_id', 'id'])->on('medications')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_medicines');
        Schema::table('marketplace_services', fn (Blueprint $t) => $t->dropColumn(['prep_instructions', 'turnaround_hours']));
    }
};
