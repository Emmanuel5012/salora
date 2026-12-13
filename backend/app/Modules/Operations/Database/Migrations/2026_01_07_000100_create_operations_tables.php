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

    private function fk(Blueprint $t, string $col, string $table, string $name): void
    {
        $t->foreign(['organization_id', $col], $name)->references(['organization_id', 'id'])->on($table)->restrictOnDelete();
    }

    public function up(): void
    {
        // ---------------------------------------------------------------- wards, beds, admissions
        Schema::create('wards', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->string('name');
            $t->string('type', 15);                                  // general|maternity|paediatric|icu|isolation|surgical|other
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'facility_id', 'name'], 'ward_name_uq');
            $t->unique(['organization_id', 'id']);
            $this->fk($t, 'facility_id', 'facilities', 'ward_facility_fk');
        });

        Schema::create('beds', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('ward_id', 26);
            $t->string('label', 30);
            $t->string('status', 15)->default('available');          // available|occupied|cleaning|out_of_service
            $t->string('status_note', 200)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'ward_id', 'label'], 'bed_label_uq');
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'facility_id', 'status'], 'bed_status_idx');
            $this->fk($t, 'ward_id', 'wards', 'bed_ward_fk');
        });

        Schema::create('admissions', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('patient_id', 26);
            $t->char('encounter_id', 26)->nullable();
            $t->char('ed_visit_id', 26)->nullable();
            $t->char('ward_id', 26);
            $t->char('bed_id', 26);                                  // current bed
            $t->char('attending_membership_id', 26)->nullable();
            $t->string('number', 30);
            $t->string('status', 12)->default('admitted');           // admitted|discharged
            $t->string('source', 15);                                // direct|emergency|referral|appointment
            $t->text('reason');                                      // encrypted
            $t->timestamp('admitted_at');
            $t->unsignedBigInteger('admitted_by');
            $t->timestamp('discharged_at')->nullable();
            $t->unsignedBigInteger('discharged_by')->nullable();
            $t->string('discharge_type', 15)->nullable();            // discharged|referred|lama|absconded|deceased
            $t->text('discharge_summary')->nullable();               // encrypted
            $t->char('active_key', 26)->nullable();                  // = patient_id while admitted: one active admission per patient
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number']);
            $t->unique(['organization_id', 'active_key'], 'adm_active_uq');
            $t->index(['organization_id', 'facility_id', 'status'], 'adm_fac_status_idx');
            $this->fk($t, 'patient_id', 'patients', 'adm_patient_fk');
            $this->fk($t, 'facility_id', 'facilities', 'adm_facility_fk');
            $this->fk($t, 'ward_id', 'wards', 'adm_ward_fk');
            $this->fk($t, 'bed_id', 'beds', 'adm_bed_fk');
        });

        Schema::create('bed_events', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('admission_id', 26);
            $t->char('bed_id', 26);
            $t->string('event', 10);                                 // assigned|vacated
            $t->unsignedBigInteger('actor_id');
            $t->timestamp('occurred_at')->useCurrent();
            $t->index(['organization_id', 'admission_id'], 'bedev_adm_idx');
            $this->fk($t, 'admission_id', 'admissions', 'bedev_adm_fk');
        });

        // ---------------------------------------------------------------- emergency
        Schema::create('ed_visits', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('patient_id', 26)->nullable();                  // unknown patients are registered later
            $t->string('number', 30);
            $t->string('temp_label', 100)->nullable();               // e.g. "Unknown adult male, brought by police"
            $t->string('arrival_mode', 15);                          // walk_in|ambulance|police|referral|other
            $t->timestamp('arrived_at');
            $t->text('complaint');                                   // encrypted
            $t->string('triage_category', 8)->nullable();            // red|orange|yellow|green|blue
            $t->timestamp('triaged_at')->nullable();
            $t->string('status', 20)->default('waiting_triage');     // waiting_triage|waiting|in_treatment|admitted|discharged|transferred|lwbs|deceased
            $t->char('clinician_membership_id', 26)->nullable();
            $t->timestamp('treatment_started_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('disposition_note', 500)->nullable();
            $t->unsignedBigInteger('registered_by');
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->unique(['organization_id', 'number']);
            $t->index(['organization_id', 'facility_id', 'status'], 'ed_fac_status_idx');
            $this->fk($t, 'facility_id', 'facilities', 'ed_facility_fk');
            $this->fk($t, 'patient_id', 'patients', 'ed_patient_fk');
        });

        Schema::create('ed_triage_assessments', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('visit_id', 26);
            $t->string('category', 8);
            $t->text('findings');                                    // encrypted (vitals and observations as free text)
            $t->unsignedBigInteger('assessed_by');
            $t->timestamp('assessed_at')->useCurrent();
            $t->index(['organization_id', 'visit_id'], 'triage_visit_idx');
            $this->fk($t, 'visit_id', 'ed_visits', 'triage_visit_fk');
        });

        // ---------------------------------------------------------------- theatre
        Schema::create('theatres', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->string('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'facility_id', 'name'], 'theatre_name_uq');
            $t->unique(['organization_id', 'id']);
            $this->fk($t, 'facility_id', 'facilities', 'theatre_facility_fk');
        });

        Schema::create('surgical_cases', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('patient_id', 26);
            $t->char('theatre_id', 26);
            $t->string('procedure_name');
            $t->string('laterality', 10)->nullable();                // left|right|bilateral|na
            $t->timestamp('scheduled_start');
            $t->timestamp('scheduled_end');
            $t->char('surgeon_membership_id', 26);
            $t->char('anaesthetist_membership_id', 26)->nullable();
            $t->string('status', 12)->default('scheduled');          // scheduled|in_progress|completed|cancelled
            $t->boolean('consent_confirmed')->default(false);
            $t->unsignedBigInteger('consent_confirmed_by')->nullable();
            $t->timestamp('consent_confirmed_at')->nullable();
            $t->text('notes')->nullable();                           // encrypted
            $t->timestamp('actual_start')->nullable();
            $t->timestamp('actual_end')->nullable();
            $t->string('cancel_reason', 300)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'theatre_id', 'scheduled_start'], 'case_theatre_time_idx');
            $this->fk($t, 'patient_id', 'patients', 'case_patient_fk');
            $this->fk($t, 'theatre_id', 'theatres', 'case_theatre_fk');
        });

        // WHO surgical safety checklist: each phase is recorded once and never edited.
        Schema::create('case_checklists', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('case_id', 26);
            $t->string('phase', 10);                                 // sign_in|time_out|sign_out
            $t->json('items');                                       // {item: true|false}
            $t->unsignedBigInteger('confirmed_by');
            $t->timestamp('confirmed_at')->useCurrent();
            $t->unique(['organization_id', 'case_id', 'phase'], 'checklist_phase_uq');
            $this->fk($t, 'case_id', 'surgical_cases', 'checklist_case_fk');
        });

        // ---------------------------------------------------------------- HR
        Schema::create('staff_profiles', function (Blueprint $t) {
            $this->base($t);
            $t->char('membership_id', 26);
            $t->string('job_title');
            $t->char('department_id', 26)->nullable();
            $t->string('employment_type', 15);                       // permanent|contract|locum|intern
            $t->date('hired_on')->nullable();
            $t->string('licence_body', 60)->nullable();              // e.g. MDCN, NMCN, PCN
            $t->text('licence_number')->nullable();                  // encrypted
            $t->date('licence_expires_on')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'membership_id'], 'staff_member_uq');
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('shifts', function (Blueprint $t) {
            $this->base($t);
            $t->char('facility_id', 26);
            $t->char('membership_id', 26);
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->string('kind', 12);                                  // day|night|on_call|other
            $t->string('status', 10)->default('planned');            // planned|cancelled
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'membership_id', 'starts_at'], 'shift_member_time_idx');
            $this->fk($t, 'facility_id', 'facilities', 'shift_facility_fk');
        });

        Schema::create('leave_requests', function (Blueprint $t) {
            $this->base($t);
            $t->char('membership_id', 26);
            $t->string('type', 12);                                  // annual|sick|maternity|paternity|study|unpaid|other
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('reason', 500)->nullable();
            $t->string('status', 10)->default('requested');          // requested|approved|rejected|cancelled
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 300)->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'membership_id', 'starts_on'], 'leave_member_idx');
        });

        Schema::create('attendance_events', function (Blueprint $t) {
            $t->id();
            $t->char('organization_id', 26);
            $t->char('facility_id', 26);
            $t->char('membership_id', 26);
            $t->string('event', 4);                                  // in|out
            $t->timestamp('occurred_at')->useCurrent();
            $t->index(['organization_id', 'membership_id', 'occurred_at'], 'att_member_idx');
            $this->fk($t, 'facility_id', 'facilities', 'att_facility_fk');
        });

        foreach (['bed_events', 'ed_triage_assessments', 'case_checklists', 'attendance_events'] as $table) {
            AppendOnly::protect($table);
        }
    }

    public function down(): void
    {
        foreach (['bed_events', 'ed_triage_assessments', 'case_checklists', 'attendance_events'] as $table) {
            AppendOnly::unprotect($table);
        }
        foreach (['attendance_events', 'leave_requests', 'shifts', 'staff_profiles', 'case_checklists', 'surgical_cases', 'theatres', 'ed_triage_assessments', 'ed_visits', 'bed_events', 'admissions', 'beds', 'wards'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
