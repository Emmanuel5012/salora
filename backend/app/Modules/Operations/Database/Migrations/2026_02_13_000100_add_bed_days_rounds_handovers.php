<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wards', fn (Blueprint $t) => $t->unsignedBigInteger('daily_rate_minor')->nullable());   // price of one bed-day; null = not charged

        // One row per calendar day of a stay, at the rate of the ward the patient was in when the day was accrued.
        Schema::create('bed_day_charges', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('admission_id', 26);
            $t->char('ward_id', 26);
            $t->date('charge_date');
            $t->unsignedBigInteger('rate_minor');                    // 0 when the ward had no rate that day: the day is recorded so it is never back-charged later
            $t->char('invoice_item_id', 26)->nullable();             // the invoice line it was billed on
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['admission_id', 'charge_date'], 'bedday_once_uq');
            $t->index(['organization_id', 'admission_id'], 'bedday_adm_ix');
            $t->foreign(['organization_id', 'admission_id'], 'bedday_adm_fk')->references(['organization_id', 'id'])->on('admissions')->restrictOnDelete();
        });

        Schema::create('ward_rounds', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26);
            $t->char('ward_id', 26);
            $t->unsignedBigInteger('started_by');
            $t->timestamp('started_at');
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->text('summary')->nullable();                         // encrypted
            $t->unsignedSmallInteger('patients_on_ward')->nullable(); // headcount when the round ended
            $t->unsignedSmallInteger('patients_seen')->nullable();
            $t->char('open_key', 26)->nullable();                    // = ward_id while the round is open: one open round per ward
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique('open_key', 'round_one_open_uq');
            $t->index(['organization_id', 'ward_id', 'started_at'], 'round_ward_ix');
            $t->foreign(['organization_id', 'ward_id'], 'round_ward_fk')->references(['organization_id', 'id'])->on('wards')->restrictOnDelete();
        });

        Schema::create('ward_round_entries', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('round_id', 26);
            $t->char('admission_id', 26);
            $t->char('patient_id', 26);
            $t->unsignedBigInteger('seen_by');
            $t->timestamp('seen_at');
            $t->text('note');                                        // encrypted
            $t->text('plan')->nullable();                            // encrypted
            $t->boolean('needs_review')->default(false);
            $t->timestamps();
            $t->unique(['round_id', 'admission_id'], 'round_entry_once_uq');
            $t->foreign(['organization_id', 'round_id'], 'round_entry_round_fk')->references(['organization_id', 'id'])->on('ward_rounds')->restrictOnDelete();
            $t->foreign(['organization_id', 'admission_id'], 'round_entry_adm_fk')->references(['organization_id', 'id'])->on('admissions')->restrictOnDelete();
        });

        Schema::create('ward_handovers', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26);
            $t->char('ward_id', 26);
            $t->string('shift', 10);                                 // morning|afternoon|night|other
            $t->unsignedBigInteger('handed_over_by');
            $t->timestamp('handed_over_at');
            $t->text('summary')->nullable();                         // encrypted; ward-level matters (staffing, equipment, incidents)
            $t->unsignedSmallInteger('patients_on_ward');
            $t->unsignedBigInteger('acknowledged_by')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'ward_id', 'handed_over_at'], 'whand_ward_ix');
            $t->foreign(['organization_id', 'ward_id'], 'whand_ward_fk')->references(['organization_id', 'id'])->on('wards')->restrictOnDelete();
        });

        Schema::create('ward_handover_items', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('handover_id', 26);
            $t->char('admission_id', 26);
            $t->char('patient_id', 26);
            $t->text('situation');                                   // encrypted (SBAR)
            $t->text('background')->nullable();
            $t->text('assessment')->nullable();
            $t->text('recommendation')->nullable();
            $t->string('risk', 10)->default('none');                 // none|watch|high
            $t->unique(['handover_id', 'admission_id'], 'whand_item_once_uq');
            $t->foreign(['organization_id', 'handover_id'], 'whand_item_fk')->references(['organization_id', 'id'])->on('ward_handovers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['ward_handover_items', 'ward_handovers', 'ward_round_entries', 'ward_rounds', 'bed_day_charges'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('wards', fn (Blueprint $t) => $t->dropColumn('daily_rate_minor'));
    }
};
