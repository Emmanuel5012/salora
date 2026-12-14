<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the platform bills an organization for its package. One invoice per subscription period (unique), amounts frozen when issued so a later price change never rewrites history.
        Schema::create('subscription_invoices', function (Blueprint $t) {
            $t->char('id', 26)->primary();
            $t->char('organization_id', 26);
            $t->char('subscription_id', 26);
            $t->string('number', 20)->unique();
            $t->string('plan_code', 60);
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3)->default('NGN');
            $t->string('status', 12)->default('issued');   // issued | paid | void
            $t->timestamp('issued_at');
            $t->date('due_date');
            $t->timestamp('paid_at')->nullable();
            $t->string('payment_reference', 100)->nullable();
            $t->string('payment_method', 30)->nullable();
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->string('void_reason', 300)->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'period_start'], 'subinv_period_uq');
            $t->index(['organization_id', 'status']);
            $t->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $t->foreign('subscription_id')->references('id')->on('subscriptions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
    }
};
