<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_schedules', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->char('department_id', 26)->nullable();
            $table->char('provider_membership_id', 26);
            $table->unsignedTinyInteger('weekday');              // 0 = Sunday .. 6 = Saturday (facility local time)
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('slot_minutes')->default(20);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'provider_membership_id']);
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $table->foreign('provider_membership_id')->references('id')->on('organization_memberships')->restrictOnDelete();
        });

        Schema::create('schedule_slots', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->char('schedule_id', 26)->nullable();
            $table->char('provider_membership_id', 26);
            $table->dateTime('starts_at');                       // UTC
            $table->dateTime('ends_at');
            $table->string('status', 10)->default('open');       // open|booked|blocked
            // The live occupant. Booking is one atomic "UPDATE ... WHERE status = 'open'", and this unique
            // column means a slot can never point at two appointments.
            $table->char('appointment_id', 26)->nullable()->unique();
            $table->timestamps();
            $table->unique(['provider_membership_id', 'starts_at']); // no duplicate slot generation
            $table->index(['organization_id', 'facility_id', 'starts_at', 'status'], 'slots_org_facility_start_status_idx');
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $table->foreign('schedule_id')->references('id')->on('doctor_schedules')->nullOnDelete();
            $table->foreign('provider_membership_id')->references('id')->on('organization_memberships')->restrictOnDelete();
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->char('department_id', 26)->nullable();
            $table->char('patient_id', 26);
            $table->char('provider_membership_id', 26)->nullable();
            $table->char('slot_id', 26)->nullable();
            $table->string('type', 20)->default('scheduled');    // scheduled|walk_in|follow_up
            $table->string('status', 20)->default('confirmed');  // requested|confirmed|checked_in|in_progress|completed|cancelled|no_show
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'facility_id', 'starts_at']);
            $table->index(['organization_id', 'patient_id', 'status']);
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $table->foreign(['organization_id', 'patient_id'])->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
            $table->foreign('slot_id')->references('id')->on('schedule_slots')->nullOnDelete();
            $table->foreign('provider_membership_id')->references('id')->on('organization_memberships')->restrictOnDelete();
        });

        Schema::create('appointment_history', function (Blueprint $table) {
            $table->id();   // strictly increasing: the order of rows IS the order of events
            $table->char('organization_id', 26);
            $table->char('appointment_id', 26);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['appointment_id', 'created_at']);
            $table->foreign(['organization_id', 'appointment_id'])->references(['organization_id', 'id'])->on('appointments')->restrictOnDelete();
        });

        Schema::create('queues', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->char('department_id', 26)->nullable();
            $table->string('name');
            $table->string('status', 10)->default('open');       // open|closed
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
        });

        Schema::create('queue_entries', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('queue_id', 26);
            $table->char('patient_id', 26);
            $table->char('appointment_id', 26)->nullable();
            $table->date('queue_date');                          // facility-local service date
            $table->unsignedInteger('ticket_number');
            $table->string('priority', 10)->default('normal');   // normal|urgent|emergency
            $table->string('status', 15)->default('waiting');    // waiting|called|in_service|completed|left|cancelled
            $table->timestamp('joined_at');
            $table->timestamp('called_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['queue_id', 'queue_date', 'ticket_number']);
            $table->index(['organization_id', 'queue_id', 'status']);
            $table->foreign(['organization_id', 'queue_id'])->references(['organization_id', 'id'])->on('queues')->restrictOnDelete();
            $table->foreign(['organization_id', 'patient_id'])->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });

        Schema::create('appointment_waitlist', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('facility_id', 26);
            $table->char('patient_id', 26);
            $table->char('provider_membership_id', 26)->nullable();
            $table->dateTime('earliest_at')->nullable();
            $table->dateTime('latest_at')->nullable();
            $table->string('status', 10)->default('waiting');    // waiting|offered|booked|cancelled
            $table->char('offered_slot_id', 26)->nullable();
            $table->timestamp('offered_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'facility_id', 'status']);
            $table->foreign(['organization_id', 'facility_id'])->references(['organization_id', 'id'])->on('facilities')->restrictOnDelete();
            $table->foreign(['organization_id', 'patient_id'])->references(['organization_id', 'id'])->on('patients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['appointment_waitlist', 'queue_entries', 'queues', 'appointment_history', 'appointments', 'schedule_slots', 'doctor_schedules'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
