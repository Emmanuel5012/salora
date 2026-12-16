<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set only on a demo organization: when it passes this time the platform suspends it (data is kept), and a platform operator can extend it.
        Schema::table('organizations', function (Blueprint $t) {
            $t->timestamp('demo_expires_at')->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropColumn('demo_expires_at');
        });
    }
};
