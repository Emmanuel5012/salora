<?php

use App\Support\Database\AppendOnly;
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
        // An unidentified patient who dies: the time and cause are kept on the visit until the patient is identified, then recorded as a death.
        Schema::table('ed_visits', function (Blueprint $t) {
            $t->timestamp('died_at')->nullable();
            $t->text('cause_of_death')->nullable();                   // encrypted
            $t->unsignedBigInteger('death_certified_by')->nullable();
        });

        Schema::create('anaesthesia_records', function (Blueprint $t) {
            $this->base($t);
            $t->char('case_id', 26);
            $t->string('technique', 12);                              // general|spinal|epidural|regional|local|sedation
            $t->unsignedTinyInteger('asa_class');                     // 1-6
            $t->boolean('emergency')->default(false);                 // the "E" suffix
            $t->text('pre_op_assessment')->nullable();                // encrypted
            $t->text('airway')->nullable();                           // encrypted
            $t->timestamp('started_at');
            $t->unsignedBigInteger('recorded_by');
            $t->timestamp('finalized_at')->nullable();
            $t->unsignedBigInteger('finalized_by')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique('case_id', 'anaes_one_per_case_uq');
            $t->foreign(['organization_id', 'case_id'], 'anaes_case_fk')->references(['organization_id', 'id'])->on('surgical_cases')->restrictOnDelete();
        });

        Schema::create('anaesthesia_events', function (Blueprint $t) {
            $this->base($t);
            $t->char('record_id', 26);
            $t->timestamp('occurred_at');
            $t->string('kind', 8);                                    // drug|fluid|vital|event
            $t->string('label', 100);                                 // drug or fluid name, vital sign name, or event name
            $t->decimal('value', 12, 3)->nullable();
            $t->string('unit', 20)->nullable();
            $t->text('note')->nullable();                             // encrypted
            $t->unsignedBigInteger('recorded_by');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'record_id', 'occurred_at'], 'anaes_event_time_ix');
            $t->foreign(['organization_id', 'record_id'], 'anaes_event_rec_fk')->references(['organization_id', 'id'])->on('anaesthesia_records')->restrictOnDelete();
        });
        AppendOnly::protect('anaesthesia_events');

        Schema::create('recovery_records', function (Blueprint $t) {
            $this->base($t);
            $t->char('case_id', 26);
            $t->timestamp('arrived_at');
            $t->unsignedBigInteger('arrived_by');
            $t->timestamp('discharged_at')->nullable();
            $t->unsignedBigInteger('discharged_by')->nullable();
            $t->string('discharged_to', 8)->nullable();               // ward|icu|home|ed|theatre
            $t->text('override_reason')->nullable();                  // encrypted: why leaving recovery below the usual score
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique('case_id', 'recovery_one_per_case_uq');
            $t->foreign(['organization_id', 'case_id'], 'recovery_case_fk')->references(['organization_id', 'id'])->on('surgical_cases')->restrictOnDelete();
        });

        Schema::create('recovery_observations', function (Blueprint $t) {
            $this->base($t);
            $t->char('recovery_id', 26);
            $t->timestamp('observed_at');
            $t->unsignedTinyInteger('aldrete_score');                 // 0-10
            $t->unsignedTinyInteger('pain_score')->nullable();        // 0-10
            $t->text('note')->nullable();                             // encrypted
            $t->unsignedBigInteger('recorded_by');
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['organization_id', 'recovery_id'], 'recovery_obs_fk')->references(['organization_id', 'id'])->on('recovery_records')->restrictOnDelete();
        });
        AppendOnly::protect('recovery_observations');

        Schema::create('case_implants', function (Blueprint $t) {
            $this->base($t);
            $t->char('case_id', 26);
            $t->char('patient_id', 26);
            $t->char('facility_id', 26);
            $t->string('device_name');
            $t->string('manufacturer', 120)->nullable();
            $t->string('model_number', 80)->nullable();
            $t->string('serial_number', 80)->nullable();
            $t->string('lot_number', 80)->nullable();
            $t->date('expiry_date')->nullable();
            $t->string('site', 100)->nullable();
            $t->unsignedBigInteger('implanted_by');
            $t->timestamp('implanted_at');
            $t->timestamp('removed_at')->nullable();
            $t->unsignedBigInteger('removed_by')->nullable();
            $t->string('removal_note', 500)->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'serial_number'], 'implant_serial_ix');
            $t->index(['organization_id', 'lot_number'], 'implant_lot_ix');
            $t->index(['organization_id', 'patient_id'], 'implant_patient_ix');
            $t->foreign(['organization_id', 'case_id'], 'implant_case_fk')->references(['organization_id', 'id'])->on('surgical_cases')->restrictOnDelete();
        });

        Schema::create('case_supplies', function (Blueprint $t) {
            $this->base($t);
            $t->char('case_id', 26);
            $t->char('item_id', 26);
            $t->char('batch_id', 26);
            $t->char('location_id', 26);
            $t->decimal('quantity', 14, 3);
            $t->unsignedBigInteger('issued_by');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'case_id'], 'supply_case_ix');
            $t->index(['organization_id', 'batch_id'], 'supply_batch_ix');
            $t->foreign(['organization_id', 'case_id'], 'supply_case_fk')->references(['organization_id', 'id'])->on('surgical_cases')->restrictOnDelete();
        });
        AppendOnly::protect('case_supplies');

        Schema::create('ed_resuscitations', function (Blueprint $t) {
            $this->base($t);
            $t->char('visit_id', 26);
            $t->timestamp('started_at');
            $t->unsignedBigInteger('started_by');
            $t->timestamp('ended_at')->nullable();
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->string('outcome', 12)->nullable();                    // rosc|deceased|transferred|stopped
            $t->char('open_key', 26)->nullable();                     // = visit_id while it runs: one resuscitation at a time per visit
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique('open_key', 'resus_one_open_uq');
            $t->foreign(['organization_id', 'visit_id'], 'resus_visit_fk')->references(['organization_id', 'id'])->on('ed_visits')->restrictOnDelete();
        });

        Schema::create('ed_resus_events', function (Blueprint $t) {
            $this->base($t);
            $t->char('resus_id', 26);
            $t->timestamp('occurred_at');
            $t->string('kind', 12);                                   // rhythm|compressions|airway|drug|shock|access|note
            $t->text('detail');                                       // encrypted (drug and dose, energy, rhythm...)
            $t->unsignedBigInteger('recorded_by');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'resus_id', 'occurred_at'], 'resus_event_time_ix');
            $t->foreign(['organization_id', 'resus_id'], 'resus_event_fk')->references(['organization_id', 'id'])->on('ed_resuscitations')->restrictOnDelete();
        });
        AppendOnly::protect('ed_resus_events');
    }

    public function down(): void
    {
        foreach (['ed_resus_events', 'recovery_observations', 'anaesthesia_events', 'case_supplies'] as $t) {
            AppendOnly::unprotect($t);
        }
        foreach (['ed_resus_events', 'ed_resuscitations', 'case_supplies', 'case_implants', 'recovery_observations', 'recovery_records', 'anaesthesia_events', 'anaesthesia_records'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('ed_visits', fn (Blueprint $t) => $t->dropColumn(['died_at', 'cause_of_death', 'death_certified_by']));
    }
};
