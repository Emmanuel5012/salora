<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->string('slug')->unique();
            $table->string('type', 30)->default('hospital');   // hospital_group|hospital|clinic|provider
            $table->string('status', 20)->default('pending');  // pending|verified|suspended|closed
            $table->char('country_code', 2)->default('NG');
            $table->string('timezone', 64)->default('Africa/Lagos');
            $table->char('default_currency', 3)->default('NGN');
            $table->string('dedicated_connection')->nullable(); // enterprise dedicated-DB hook (Phase 11)
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('organization_settings', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->string('key', 120);
            $table->json('value')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'key']);
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('organization_domains', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->string('domain')->unique();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('name');
            $table->boolean('is_core')->default(false);
            $table->timestamps();
        });

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('name');
            $table->string('billing_interval', 20)->default('monthly'); // monthly|yearly
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->char('currency', 3)->default('NGN');
            $table->json('limits')->nullable();                          // e.g. {"facilities":1,"users":25}
            $table->json('included_modules')->nullable();                // module codes
            $table->boolean('is_public')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 20)->default('trialing'); // trialing|active|past_due|cancelled|expired
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('cancel_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
            $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
            $table->foreign('plan_id')->references('id')->on('subscription_plans')->restrictOnDelete();
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('subscription_id', 26);
            $table->unsignedBigInteger('module_id')->nullable();
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->timestamps();
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
            $table->foreign('module_id')->references('id')->on('modules')->nullOnDelete();
        });

        Schema::create('organization_modules', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('organization_id', 26);
            $table->unsignedBigInteger('module_id');
            $table->string('source', 20)->default('plan'); // plan|addon|override|core
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'module_id']);
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('module_id')->references('id')->on('modules')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['organization_modules', 'subscription_items', 'subscriptions', 'subscription_plans', 'modules', 'organization_domains', 'organization_settings', 'organizations'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
