<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_memberships', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->unsignedBigInteger('user_id');
            $table->string('status', 20)->default('active'); // active|suspended|removed
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->unique(['organization_id', 'user_id']);
            $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('user_facilities', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('membership_id', 26);
            $table->char('facility_id', 26);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->unique(['membership_id', 'facility_id']);
            $table->foreign('membership_id')->references('id')->on('organization_memberships')->cascadeOnDelete();
            $table->foreign('facility_id')->references('id')->on('facilities')->cascadeOnDelete();
        });

        Schema::create('user_departments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->char('membership_id', 26);
            $table->char('department_id', 26);
            $table->timestamps();
            $table->unique(['membership_id', 'department_id']);
            $table->foreign('membership_id')->references('id')->on('organization_memberships')->cascadeOnDelete();
            $table->foreign('department_id')->references('id')->on('departments')->cascadeOnDelete();
        });

        Schema::create('user_mfa_methods', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('type', 20);                 // totp
            $table->text('secret');                     // encrypted via model cast
            $table->text('recovery_codes')->nullable(); // encrypted JSON of hashed codes
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'type']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('login_logs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('email_attempted')->index();
            $table->string('outcome', 30);              // success|failed|locked|mfa_failed
            $table->string('reason', 100)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 250)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('access_grants', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->unsignedBigInteger('grantee_user_id');
            $table->string('kind', 20);                  // support|break_glass|delegation
            $table->string('scope', 20);                 // organization|facility|patient
            $table->string('scope_id', 26)->nullable();
            $table->text('justification');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('reviewed_at')->nullable(); // retrospective break-glass review
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'grantee_user_id', 'expires_at']);
            $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
            $table->foreign('grantee_user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['access_grants', 'login_logs', 'user_mfa_methods', 'user_departments', 'user_facilities', 'organization_memberships'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
