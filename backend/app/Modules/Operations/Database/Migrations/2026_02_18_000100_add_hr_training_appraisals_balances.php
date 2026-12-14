<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Days that are not working days for leave counting. The system ships none: Nigerian holidays move from year to year, so the hospital enters its own.
        Schema::create('public_holidays', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->date('holiday_date');
            $t->string('name', 120);
            $t->timestamps();
            $t->unique(['organization_id', 'holiday_date'], 'holiday_date_uq');
        });

        // A yearly allowance per person and leave type, in working days. No row for a type means that type is not capped.
        Schema::create('leave_entitlements', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('membership_id', 26);
            $t->unsignedSmallInteger('year');
            $t->string('type', 12);
            $t->decimal('days_allowed', 5, 1);
            $t->timestamps();
            $t->unique(['organization_id', 'membership_id', 'year', 'type'], 'entitlement_uq');
        });

        Schema::create('training_courses', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->string('name');
            $t->unsignedSmallInteger('validity_months')->nullable();  // null = never expires
            $t->boolean('mandatory')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'name'], 'course_name_uq');
            $t->unique(['organization_id', 'id']);
        });

        Schema::create('training_records', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('membership_id', 26);
            $t->char('course_id', 26);
            $t->date('completed_on');
            $t->date('expires_on')->nullable();
            $t->string('certificate_ref', 100)->nullable();
            $t->unsignedBigInteger('recorded_by');
            $t->timestamps();
            $t->index(['organization_id', 'membership_id', 'course_id', 'completed_on'], 'training_person_ix');
            $t->foreign(['organization_id', 'course_id'], 'training_course_fk')->references(['organization_id', 'id'])->on('training_courses')->restrictOnDelete();
        });

        Schema::create('appraisals', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('membership_id', 26);
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedBigInteger('appraiser_user_id');
            $t->json('ratings')->nullable();                          // {competency: 1-5}
            $t->decimal('overall', 3, 2)->nullable();                 // the mean of the ratings
            $t->text('strengths')->nullable();                        // encrypted
            $t->text('improvement_areas')->nullable();                // encrypted
            $t->text('goals')->nullable();                            // encrypted
            $t->string('status', 12)->default('draft');               // draft|submitted|acknowledged
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->text('staff_comment')->nullable();                    // encrypted
            $t->timestamps();
            $t->unique(['organization_id', 'membership_id', 'period_start', 'period_end'], 'appraisal_period_uq');
        });
    }

    public function down(): void
    {
        foreach (['appraisals', 'training_records', 'training_courses', 'leave_entitlements', 'public_holidays'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
