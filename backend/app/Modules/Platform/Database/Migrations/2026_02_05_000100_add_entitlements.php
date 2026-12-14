<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a plan allows beyond modules. The platform may override single keys for one subscription (a contract), never silently: it is audited.
        Schema::table('subscription_plans', function (Blueprint $t) {
            $t->json('entitlements')->nullable();
        });
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->json('entitlement_overrides')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', fn (Blueprint $t) => $t->dropColumn('entitlement_overrides'));
        Schema::table('subscription_plans', fn (Blueprint $t) => $t->dropColumn('entitlements'));
    }
};
